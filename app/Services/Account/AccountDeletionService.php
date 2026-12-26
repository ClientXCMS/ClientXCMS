<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Services\Account;

use App\Abstracts\AbstractGatewayType;
use App\Core\Gateway\PaymentTypeNotFoundType;
use App\Exceptions\PaymentProviderRemovalException;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Gateway;
use App\Models\Provisioning\Service;
use App\Services\Billing\PaymentProviderRemovalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AccountDeletionService
{
    public function canDelete(Customer $customer): bool
    {
        return empty($this->getBlockingReasons($customer));
    }

    public function getBlockingReasons(Customer $customer): array
    {
        $reasons = [];

        $activeServices = $customer->services(true)
            ->whereIn('status', [
                Service::STATUS_ACTIVE,
                Service::STATUS_PENDING,
                Service::STATUS_SUSPENDED,
            ])
            ->where(function ($query) {
                $query->whereNull('cancelled_at')
                    ->orWhereNull('cancelled_reason')
                    ->orWhere('is_cancelled', true);
            })
            ->get();

        if ($activeServices->isNotEmpty()) {
            $reasons['active_services'] = [
                'count' => $activeServices->count(),
                'services' => $activeServices->pluck('name', 'id')->toArray(),
            ];
        }

        $pendingInvoices = $customer->getPendingInvoices();
        if ($pendingInvoices->isNotEmpty()) {
            $reasons['pending_invoices'] = [
                'count' => $pendingInvoices->count(),
                'invoices' => $pendingInvoices->pluck('invoice_number', 'id')->toArray(),
            ];
        }

        return $reasons;
    }

    public const REASON_MANUAL = 'manual';

    public function delete(Customer $customer, bool $force = false, string $reason = self::REASON_MANUAL): bool
    {
        if (! $force && ! $this->canDelete($customer)) {
            throw new AccountDeletionException(
                __('client.profile.delete.has_blocking_reasons'),
                $this->getBlockingReasons($customer)
            );
        }

        $leftAtProviders = $this->forgetPaymentProviders($customer);
        $this->cancelScheduledServices($customer);

        return DB::transaction(function () use ($customer, $reason, $leftAtProviders) {
            $customerId = $customer->id;
            $staffId = current_staff()?->id;

            $customer->tickets()
                ->where('status', 'open')
                ->update([
                    'status' => 'closed',
                    'closed_at' => now(),
                ]);

            $customer->tickets()->update(['customer_id' => null]);
            $customer->invoices()->update(['customer_id' => null]);

            \App\Models\Store\CouponUsage::where('customer_id', $customer->id)
                ->update(['customer_id' => null]);
            $customer->customerNotes()->delete();
            if ($customer->twoFactorEnabled()) {
                $customer->twoFactorDisable();
            }
            Cache::forget('payment_methods_'.$customer->id);
            $customer->tokens()->delete();
            $customer->passkeys()->delete();
            $customer->metadata()->delete();
            $customer->delete();

            foreach ($leftAtProviders as [$gateway, $references, $error]) {
                app(PaymentProviderRemovalService::class)->record($gateway, $customerId, $references, $error);
            }

            // Logged after the deletion: the observer wipes the logs of the account it is deleting.
            ActionLog::log(
                ActionLog::ACCOUNT_DELETED,
                Customer::class,
                $customerId,
                $staffId,
                $customerId,
                ['reason' => $reason]
            );

            return true;
        });
    }

    // Runs before the transaction: providers find the customer through its metadata, and no lock is held during their calls.
    private function forgetPaymentProviders(Customer $customer): array
    {
        $left = [];
        foreach (Gateway::all() as $gateway) {
            $type = null;
            try {
                $type = $gateway->paymentType();
                if ($type instanceof AbstractGatewayType) {
                    $type->forgetCustomer($customer);
                }
            } catch (\Throwable $e) {
                // The provider message can echo the customer details: only the exception class is kept.
                logger()->warning('Payment provider data could not be removed on account deletion.', [
                    'gateway' => $gateway->uuid,
                    'customer_id' => $customer->id,
                    'error' => $e::class,
                ]);
                // A type that is not loaded cannot tell whether it ever held anything: the warning is all there is.
                if (! $type instanceof PaymentTypeNotFoundType) {
                    $left[] = [$gateway->uuid, $e instanceof PaymentProviderRemovalException ? $e->references : [], AbstractGatewayType::errorSummary($e)];
                }
            }
        }

        return $left;
    }

    private function cancelScheduledServices(Customer $customer): void
    {
        $customer->services(true)
            ->whereNotNull('cancelled_at')
            ->whereNotNull('cancelled_reason')
            ->where('is_cancelled', false)
            ->get()
            ->each(fn (Service $service) => $service->markAsCancelled());
    }

    public function formatBlockingReasons(array $reasons): string
    {
        $messages = [];

        if (isset($reasons['active_services'])) {
            $messages[] = __('client.profile.delete.has_active_services', [
                'count' => $reasons['active_services']['count'],
            ]);
        }

        if (isset($reasons['pending_invoices'])) {
            $messages[] = __('client.profile.delete.has_pending_invoices', [
                'count' => $reasons['pending_invoices']['count'],
            ]);
        }

        return implode(' ', $messages);
    }

    public static function getDeletedUserPlaceholder(): string
    {
        return __('client.profile.delete.deleted_user_placeholder');
    }
}
