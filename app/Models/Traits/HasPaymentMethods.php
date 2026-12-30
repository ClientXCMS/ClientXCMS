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

namespace App\Models\Traits;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Services\Billing\SavedPaymentService;
use App\Services\Store\GatewayService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

trait HasPaymentMethods
{
    public function getDefaultPaymentMethod()
    {
        if ($this->hasMetadata('default_payment_method')) {
            return $this->getMetadata('default_payment_method');
        }

        return null;
    }

    public function setDefaultPaymentMethod($paymentMethod)
    {
        $this->attachMetadata('default_payment_method', $paymentMethod);
    }

    /** To call once the provider removed a method: the default and the renewals that used it move to a method that is left. Returns what the customer is told. */
    public function movePaymentsFrom(PaymentMethodSourceDTO $removed): string
    {
        $left = $this->paymentMethods()->where('id', '!=', $removed->id);

        return DB::transaction(function () use ($removed, $left) {
            $current = $this->getDefaultPaymentMethod();
            $isDefault = $current === $removed->id;
            $used = $isDefault ? [$removed->id, Subscription::DEFAULT_PAYMENT_METHOD] : [$removed->id];
            $renewals = Subscription::where('customer_id', $this->id)->where('state', 'active')->whereIn('payment_method_id', $used)->exists();
            Subscription::where('customer_id', $this->id)->where('payment_method_id', $removed->id)->update(['payment_method_id' => Subscription::DEFAULT_PAYMENT_METHOD]);

            $next = $left->firstWhere('id', $current) ?? $left->first();
            $notice = match (true) {
                ! $renewals => __('client.payment-methods.deleted'),
                $next === null => __('client.payment-methods.deleted_last'),
                default => __('client.payment-methods.deleted_next', ['method' => $next->title()]),
            };
            if ($next === null && $isDefault) {
                $this->detachMetadata('default_payment_method');
            } elseif ($next !== null && $next->id !== $current && ($isDefault || $renewals)) {
                $this->setDefaultPaymentMethod($next->id);
            }

            return $notice;
        });
    }

    public function paymentMethods()
    {
        return Cache::rememberForever('payment_methods_'.$this->id, function () {
            /** @var \App\Models\Billing\Gateway[] $gateways */
            $gateways = GatewayService::getAvailable();

            return collect($gateways)->map(function ($gateway) {
                return $gateway->paymentType()->getSources($this);
            })->flatten();
        });
    }

    public function getPaymentMethodsArray(bool $idOnly = false): \Illuminate\Support\Collection
    {
        $paymentmethods = $this->paymentMethods();
        if ($paymentmethods->isNotEmpty()) {
            $paymentmethods = collect(['default' => __('client.payment-methods.default')])->merge($paymentmethods->mapWithKeys(function (PaymentMethodSourceDTO $sourceDTO) use ($idOnly) {
                return [$sourceDTO->id => $idOnly ? $sourceDTO->id : $sourceDTO->title()];
            }));
        }

        return $paymentmethods;
    }

    public function payInvoiceWithPaymentMethod(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO)
    {
        // The page may have been opened before the invoice was closed: read its status again before anything is charged.
        if (! $invoice->refresh()->canPay()) {
            throw new WrongPaymentException($invoice->notPayableMessage());
        }
        $gateway = Gateway::getAvailable()->where('uuid', $sourceDTO->gateway_uuid)->first();

        if ($gateway === null) {
            throw new WrongPaymentException(__('store.checkout.gateway_not_found'));
        }
        $paymentType = $gateway->paymentType();
        if ($paymentType === null) {
            throw new WrongPaymentException(__('store.checkout.gateway_not_found'));
        }

        return SavedPaymentService::charge($invoice, $paymentType, $sourceDTO);
    }

    public function getSourceById(string $id): PaymentMethodSourceDTO
    {
        if ($id === 'default') {
            // Not every provider chooses a default method when a customer adds one.
            $id = $this->getDefaultPaymentMethod() ?? $this->paymentMethods()->first()?->id;
        }
        $source = $this->paymentMethods()->where('id', $id)->first();
        if ($source === null) {
            throw new WrongPaymentException(__('store.checkout.payment_method_not_found'));
        }

        return $source;

    }
}
