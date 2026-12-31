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

namespace App\Services\Provisioning;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\DTO\Store\UpgradeDTO;
use App\Exceptions\ExternalApiException;
use App\Exceptions\MissingRenewalPriceException;
use App\Exceptions\PaymentRefusedException;
use App\Exceptions\WrongPaymentException;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ServiceService
{
    public static function changeServiceStatus(Request $request, Service $service, string $status): array
    {
        if ($status == 'unsuspend') {
            $result = $service->unsuspend();
        } elseif ($status == 'suspend') {
            $result = $service->suspend(filled($request->get('reason')) ? $request->get('reason') : Service::SUSPEND_REASON_UNSPECIFIED, $request->boolean('notify'));
        } elseif ($status == 'expire') {
            $result = $service->expire($request->boolean('force', true));
            $status = 'terminate';
        } elseif ($status == 'cancel_delivery') {
            $invoice = $service->serviceRenewals->first()?->invoice;
            $invoice?->withdrawService($service);
            // A paid invoice stays open for delivery: its line is closed, or the next scheduled run delivers the service.
            $service->pendingInvoiceItems()->get()->each->cancel();
            $result = $service->cancel('Cancelled by delivery', new \DateTime, true);
            $result->data['paid_invoice'] = $invoice?->status === Invoice::STATUS_PAID ? $invoice->invoice_number : null;
            $status = 'cancel';
        } elseif ($status == 'cancel') {
            if ($service->cancelled_at != null) {
                $result = $service->uncancel();
                $status = 'uncancel';
            } else {
                $reason = CancellationReason::find($request->get('reason'))->reason ?? 'No reason provided';
                $date = $request->expiration == 'end_of_period' ? $service->expires_at : new \DateTime;
                $result = $service->cancel($reason, $date, $request->get('expiration') == 'now');
            }
        } else {
            $result = new ServiceStateChangeDTO($service, false, 'Invalid status');
        }

        return [
            $result, $status,
        ];
    }

    /**
     * Ends the service on its server, then deletes it. A service that its server refuses to end is kept.
     * One already ended here is deleted in any case, a server that is gone must not hold it forever: the result still says what was refused.
     */
    public static function terminateAndDelete(Service $service): ServiceStateChangeDTO
    {
        $alreadyEnded = $service->status === Service::STATUS_EXPIRED;
        $result = $service->expire();
        if (! $result->success && ! $alreadyEnded) {
            return new ServiceStateChangeDTO($service, false, __('provisioning.admin.services.delete_refused', ['error' => $result->message]));
        }
        $service->delete();

        return $result;
    }

    /**
     * @param  Service  $service  - service to create invoice for
     * @param  string  $billing  - billing type
     * @param  string  $mode  - InvoiceService::CREATE_INVOICE or InvoiceService::APPEND_SERVICE
     * @param  int|null  $invoice_id  - append to existing invoice
     *
     * @throws \WrongPaymentException
     */
    public static function createRenewalInvoice(Service $service, string $billing, string $mode = InvoiceService::CREATE_INVOICE, ?int $invoice_id = null): Invoice
    {
        if ($service->billing == 'onetime') {
            throw new WrongPaymentException('Cannot create invoice for onetime billing');
        }

        if (! in_array($mode, [InvoiceService::CREATE_INVOICE, InvoiceService::APPEND_SERVICE], true)) {
            throw new WrongPaymentException('Invalid mode for invoice creation');
        }

        try {
            return self::issueRenewalInvoice($service, $billing, $mode, $invoice_id);
        } catch (MissingRenewalPriceException $e) {
            // Written once the transaction is undone. Another period, asked for a single invoice, is answered on screen.
            if ($billing === $service->billing) {
                $service->reportMissingRenewalPrice($e);
            }
            throw $e;
        }
    }

    private static function issueRenewalInvoice(Service $service, string $billing, string $mode, ?int $invoice_id): Invoice
    {
        return Invoice::holding(function () use ($service, $mode, $invoice_id) {
            $waiting = self::waitingRenewals($service)->pluck('invoice_id');

            return [Invoice::servicesOn($waiting)->push($service->id), $waiting->push($mode === InvoiceService::APPEND_SERVICE ? $invoice_id : null)];
        }, function () use ($service, $billing, $mode, $invoice_id) {
            if (Service::whereKey($service->id)->doesntExist()) {
                throw new WrongPaymentException('Service not found while locking for renewal');
            }
            $service->refresh();
            if ($service->cancelled_at !== null) {
                throw new WrongPaymentException(__('provisioning.admin.services.renewals.cancelled'));
            }

            // Checked first: what follows may cancel the renewal already waiting.
            $target = null;
            if ($mode === InvoiceService::APPEND_SERVICE) {
                $target = Invoice::find($invoice_id) ?? throw new WrongPaymentException(__('provisioning.admin.services.invoice_not_found'));
                $target->ensureAcceptsService($service);
            }

            $existingInvoice = self::findReusablePendingInvoice($service, $billing);
            if ($existingInvoice !== null) {
                if ($service->invoice_id !== $existingInvoice->id) {
                    $service->update(['invoice_id' => $existingInvoice->id]);
                }

                return $existingInvoice;
            }

            // Checked before the renewal already waiting is cancelled.
            $service->nextPeriodPrice($billing);

            if ($target !== null && ServiceRenewals::releaseSettledFor($service) === $target->id) {
                throw new WrongPaymentException(__('admin.invoices.draft.renewal_pending', ['id' => $target->id]));
            }

            // Either nothing pending, or pending but with a different billing
            // cycle. In the latter case findReusablePendingInvoice returned
            // null and we still must clean up.
            self::cancelStalePendingRenewals($service, $billing);

            if ($target === null) {
                $invoice = InvoiceService::createInvoiceFromService($service, $billing);
                $service->update(['invoice_id' => $invoice->id]);

                return $invoice;
            }

            InvoiceService::appendServiceOnExistingInvoice($service, $target, $billing);
            $service->update(['invoice_id' => $target->id]);

            return $target;
        });
    }

    private static function waitingRenewals(Service $service): Builder
    {
        return ServiceRenewals::where('service_id', $service->id)->where('status', ServiceRenewals::STATUS_PENDING)->whereNull('renewed_at');
    }

    /**
     * Locate an open pending invoice we can safely reuse for the requested
     * billing cycle. Returns null if there is nothing pending, or if the
     * pending invoice targets a different billing cycle (caller is expected
     * to cancel it before issuing a new one).
     */
    private static function findReusablePendingInvoice(Service $service, string $requestedBilling): ?Invoice
    {
        $renewal = self::waitingRenewals($service)->orderByDesc('id')->first();

        if ($renewal === null) {
            return null;
        }

        /** @var Invoice|null $invoice */
        $invoice = Invoice::find($renewal->invoice_id);
        // An invoice that also holds an upgrade is not the renewal the customer (or the subscription) asks for.
        if ($invoice === null || ! $invoice->canPay() || $invoice->items->contains('type', 'upgrade')) {
            return null;
        }

        $existingItem = $invoice->items()
            ->where('type', 'renewal')
            ->where('related_id', $service->id)
            ->first();

        if ($existingItem === null) {
            return null;
        }

        $existingBilling = $existingItem->data['billing'] ?? null;

        return $existingBilling === $requestedBilling ? $invoice : null;
    }

    /**
     * Cancel any pending renewal row + its invoice for this service so a
     * fresh renewal can be created without tripping the partial unique
     * `pending_lock_key`. Safe to call when there is nothing pending.
     *
     * @throws PaymentRefusedException when the invoice is being paid or holds something else than this service
     */
    private static function cancelStalePendingRenewals(Service $service, string $requestedBilling): void
    {
        $renewals = self::waitingRenewals($service)->get();

        foreach ($renewals as $renewal) {
            $invoice = Invoice::find($renewal->invoice_id);
            // Earlier versions gave this row to the invoice of an upgrade: that one stays open, only the row is released.
            if ($invoice !== null && $invoice->isUnpaid() && ! $invoice->items->contains('type', 'upgrade')) {
                if ($invoice->canPay() && $invoice->hasPaymentInProgress()) {
                    throw new PaymentRefusedException(__('client.invoices.service_being_paid', ['number' => $invoice->identifier()]));
                }
                if ($invoice->canPay() && $invoice->concernsMoreThan($service)) {
                    throw new PaymentRefusedException(__('client.invoices.service_on_shared_invoice', ['number' => $invoice->identifier()]));
                }
                $invoice->closeFor($service, 'renewal_replaced');
            }
            // A draft cannot be paid: the service leaves it, so that its period is invoiced once.
            $onDraft = $invoice?->isDraft() && ! $invoice->items->contains('type', 'upgrade') && $invoice->items->where('type', 'renewal')->contains('related_id', $service->id);
            if ($onDraft && ! $invoice->withdrawLinesOf($service)) {
                if ($invoice->concernsMoreThan($service)) {
                    throw new PaymentRefusedException(__('client.invoices.service_on_shared_invoice', ['number' => $invoice->identifier()]));
                }
                $invoice->cancel();
            }
            if ($invoice?->status === Invoice::STATUS_PAID) {
                // Kept, as its delivery may still be running and then records the renewal on this row.
                ServiceRenewals::whereKey($renewal->id)->whereNull('renewed_at')->update(['status' => ServiceRenewals::STATUS_CANCELLED]);
            } else {
                ServiceRenewals::cancelWaiting(fn (Builder $query) => $query->whereKey($renewal->id));
            }
        }

        if ($service->invoice_id !== null) {
            $linked = Invoice::find($service->invoice_id);
            if ($linked === null || ! $linked->canPay()) {
                $service->update(['invoice_id' => null]);
            }
        }
    }

    /** The open renewal and upgrade invoices of a service, whether or not the service is linked to them. */
    private static function openInvoices(Service $service, array $types, array $statuses = [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED]): Collection
    {
        $upgrades = Upgrade::where('service_id', $service->id)->where('upgraded', false)->select('id');
        $lines = InvoiceItem::query()
            ->whereIn('type', $types)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('type', 'renewal')->where('related_id', $service->id))
                ->orWhere(fn ($query) => $query->where('type', 'upgrade')->whereIn('related_id', $upgrades)));

        return Invoice::whereIn('id', $lines->select('invoice_id'))->whereIn('status', $statuses)->get();
    }

    /**
     * An upgrade or a change of cycle puts the open invoices of the service out of date. Refused while the customer is
     * paying one of them: the money would arrive for an invoice that can no longer be applied. A renewal is never refused
     * because of an upgrade: a change of cycle that comes with one does not look at the upgrades.
     *
     * @throws PaymentRefusedException
     */
    public static function refuseWhileBeingPaid(Service $service, ?Invoice $except = null, bool $withUpgrades = true): void
    {
        $invoice = self::openInvoices($service, ['renewal', 'upgrade'])
            ->first(fn (Invoice $invoice) => $invoice->id !== $except?->id && $invoice->hasPaymentInProgress() && $invoice->canPay()
                && ($withUpgrades || ! $invoice->items->contains('type', 'upgrade')));
        if ($invoice !== null) {
            throw new PaymentRefusedException(__('client.invoices.service_being_paid', ['number' => $invoice->identifier()]));
        }
    }

    /**
     * Tidies up after a payment or the end of a service. No check depends on it: Invoice::canPay() refuses an outdated
     * invoice whatever its status. Never throws, so that it cannot stop a delivery.
     */
    public static function closeOutdatedInvoices(Service $service, string $reason): void
    {
        self::closeInvoices(self::openInvoices($service, ['renewal', 'upgrade'])->filter(fn (Invoice $invoice) => $invoice->isOutdated()), $service, $reason);
    }

    /** To call once the end of a service is saved. One that will end with its period only has useless renewals. */
    public static function closeInvoicesOfEndedService(Service $service, array $types = ['renewal', 'upgrade']): void
    {
        $invoices = self::openInvoices($service, $types, [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED, Invoice::STATUS_DRAFT]);
        if ($service->invoice_id !== null && ($linked = Invoice::find($service->invoice_id)) !== null) {
            $invoices = $invoices->push($linked)->unique('id');
        }
        self::closeInvoices($invoices, $service, 'service_ended');
        // The caller goes on with its own copy of the service.
        $service->invoice_id = Service::withTrashed()->whereKey($service->id)->value('invoice_id');
        $service->syncOriginalAttribute('invoice_id')->unsetRelation('invoice');
    }

    private static function closeInvoices(Collection $invoices, Service $service, string $reason): void
    {
        foreach ($invoices as $invoice) {
            try {
                $invoice->closeFor($service, $reason);
            } catch (\Exception $e) {
                report($e);
            }
        }
    }

    /**
     * @return Service|Upgrade
     *
     * @throws \WrongPaymentException
     * @throws ExternalApiException when the server refuses the upgrade, with its reason
     */
    public static function upgradeService(Service $service, Product $product, string $type)
    {
        if ($type == UpgradeDTO::MODE_INVOICE) {
            $invoice = InvoiceService::createInvoiceFromUpgrade($service, $product);

            return $invoice;
        } elseif ($type == UpgradeDTO::MODE_NO_INVOICE) {
            $dto = new UpgradeDTO($service);
            $upgrade = $dto->createUpgrade($product);
            $result = $upgrade->deliver();
            if (! $result->success) {
                throw new ExternalApiException($result->message);
            }

            return $upgrade;
        } else {
            throw new \WrongPaymentException('Invalid upgrade type');
        }
    }
}
