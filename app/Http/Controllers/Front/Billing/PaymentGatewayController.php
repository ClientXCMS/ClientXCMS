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

namespace App\Http\Controllers\Front\Billing;

use App\Exceptions\WrongPaymentException;
use App\Http\Controllers\Controller;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PaymentGatewayController extends Controller
{
    public function notification(Request $request, string $gateway)
    {
        try {
            $gateway = Gateway::where('uuid', $gateway)->first();
            abort_if(! $gateway, 404);

            return $gateway->paymentType()->notification($gateway, $request);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());

            return abort(404);
        }
    }

    public function cancel(Invoice $invoice)
    {
        abort_unless(auth('web')->user()->hasInvoicePermission($invoice, 'invoice.pay'), 403);

        if (! $invoice->canPay()) {
            return redirect()->route('front.invoices.show', $invoice);
        }
        $invoice->cancelUnlessPaid();

        return redirect()->route('front.invoices.show', $invoice)->with('warning', __('global.invoice_was_cancelled'));
    }

    public function return(Request $request, Invoice $invoice, string $gateway)
    {
        try {
            abort_unless(auth('web')->user()->hasInvoicePermission($invoice, 'invoice.pay'), 403);
            if ($invoice->status !== Invoice::STATUS_PENDING) {
                return redirect()->route('front.invoices.show', $invoice);
            }

            $gateway = Gateway::where('uuid', $gateway)->first();
            abort_if(! $gateway, 404);
            abort_if($gateway->status === 'hidden' && $gateway->uuid != 'none', 403);
            abort_if($invoice->paymethod !== $gateway->uuid, 403);
            if ($gateway->minimal_amount > 0 && $invoice->total < $gateway->minimal_amount) {
                return redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.minimal_amount'));
            }

            return $gateway->processPayment($invoice, $request);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());

            return redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.wrong_payment'));
        }
    }

    public function sourceReturn(Request $request, string $gateway)
    {
        try {
            $gateway = Gateway::where('uuid', $gateway)->first();
            abort_if(! $gateway, 404);
            if (method_exists($gateway->paymentType(), 'sourceReturn')) {
                $response = $gateway->paymentType()->sourceReturn($request);
                // The method was added on the page of the provider: the list read before does not hold it.
                Cache::forget('payment_methods_'.auth('web')->id());

                return $response;
            }

            return abort(404);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());

            return redirect('/');
        }
    }
}
