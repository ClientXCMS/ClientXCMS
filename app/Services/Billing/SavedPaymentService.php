<?php

namespace App\Services\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\GatewayTypeInterface;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Models\Billing\Invoice;

class SavedPaymentService
{
    /** Charges a saved payment method. The invoice names it before the charge, so that it is stored together with the payment. */
    public static function charge(Invoice $invoice, GatewayTypeInterface $gateway, PaymentMethodSourceDTO $source): GatewayPayInvoiceResultDTO
    {
        $previous = $invoice->only('paymethod', 'payment_method_id');
        $invoice->fill(['paymethod' => $source->gateway_uuid, 'payment_method_id' => $source->id]);
        $success = false;
        try {
            $result = $gateway->payInvoice($invoice, $source);
            $success = $result->success;

            return $result;
        } finally {
            if ($success) {
                $invoice->save();
            } elseif ($invoice->canPay()) {
                $invoice->fill($previous)->save();
            }
        }
    }
}
