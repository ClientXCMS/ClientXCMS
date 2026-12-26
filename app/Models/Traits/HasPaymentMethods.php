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
use App\Exceptions\PaymentRefusedException;
use App\Exceptions\WrongPaymentException;
use App\Models\Billing\Invoice;
use App\Services\Store\GatewayService;
use Illuminate\Support\Facades\Cache;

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

    public function getPaymentMethodsArray(bool $idOnly = false, ?string $currency = null): \Illuminate\Support\Collection
    {
        $paymentmethods = $this->paymentMethods();
        if ($currency !== null) {
            $accepted = GatewayService::getAvailableFor($currency)->pluck('uuid');
            $paymentmethods = $paymentmethods->filter(fn (PaymentMethodSourceDTO $sourceDTO) => $accepted->contains($sourceDTO->gateway_uuid));
        }
        if ($paymentmethods->isNotEmpty()) {
            $paymentmethods = collect(['default' => __('client.payment-methods.default')])->merge($paymentmethods->mapWithKeys(function (PaymentMethodSourceDTO $sourceDTO) use ($idOnly) {
                return [$sourceDTO->id => $idOnly ? $sourceDTO->id : $sourceDTO->title()];
            }));
        }

        return $paymentmethods;
    }

    public function payInvoiceWithPaymentMethod(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO)
    {
        if (($refusal = $invoice->refusePayment()) !== null) {
            throw new PaymentRefusedException($refusal);
        }
        $gateway = GatewayService::findAvailableFor($sourceDTO->gateway_uuid, $invoice->currency);

        if ($gateway === null) {
            throw new WrongPaymentException(__('store.checkout.gateway_not_found'));
        }
        $paymentType = $gateway->paymentType();
        if ($paymentType === null) {
            throw new WrongPaymentException(__('store.checkout.gateway_not_found'));
        }

        $result = $paymentType->payInvoice($invoice, $sourceDTO);
        if (! $result->success) {
            // The gateway reply can carry provider internals: customers get a generic message, the reply stays here.
            logger()->warning('Saved payment method charge failed.', ['invoice_id' => $invoice->id, 'gateway' => $gateway->uuid, 'reason' => $result->message]);
        }

        return $result;
    }

    public function getSourceById(string $id): PaymentMethodSourceDTO
    {
        if ($id === 'default') {
            $id = $this->getDefaultPaymentMethod();
        }
        $source = $this->paymentMethods()->where('id', $id)->first();
        if ($source === null) {
            throw new WrongPaymentException(__('store.checkout.payment_method_not_found'));
        }

        return $source;

    }
}
