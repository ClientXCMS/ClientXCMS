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

use App\Abstracts\AbstractGatewayType;
use App\Exceptions\BusyInvoiceException;
use App\Exceptions\WrongPaymentException;
use App\Http\Controllers\Controller;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
        $this->authorize('access', [$invoice, 'invoice.pay']);
        // Only an invoice that is still payable can be cancelled from here.
        if (! $invoice->isUnpaid()) {
            return redirect()->route('front.invoices.show', $invoice);
        }
        // Left the page of another gateway while a direct debit is on its way: the money will arrive.
        if ($invoice->hasPaymentInProgress()) {
            return redirect()->route('front.invoices.show', $invoice)->with('warning', __('client.invoices.payment_pending'));
        }

        try {
            $invoice->cancelUnpaid();
        } catch (BusyInvoiceException $e) {
            // The previous page can be the one of the provider.
            return redirect()->route('front.invoices.show', $invoice)->with('error', $e->customerMessage());
        }

        return redirect()->route('front.invoices.show', $invoice)->with('warning', __('global.invoice_was_cancelled'));
    }

    public function return(Request $request, Invoice $invoice, string $gateway)
    {
        try {
            $this->authorize('access', [$invoice, 'invoice.pay']);
            $gateway = Gateway::where('uuid', $gateway)->first();
            if (! $invoice->canPay()) {
                return $this->returnToUnpayableInvoice($invoice, $gateway);
            }
            abort_if(! $gateway, 404);
            abort_if($gateway->status === 'hidden' && $gateway->uuid != 'none', 403);
            abort_if($invoice->paymethod !== $gateway->uuid, 403);
            abort_unless(auth('web')->user()->canPayInvoiceWithGateway($invoice, $gateway->uuid), 403);
            if ($gateway->minimal_amount > 0 && $invoice->amountDue() < $gateway->minimal_amount) {
                return redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.minimal_amount'));
            }
            // Before the gateway captures anything. Money already taken is applied as long as the invoice can be paid.
            if (($refusal = $invoice->refusePayment()) !== null && $this->paymentTaken($invoice, $gateway) === null) {
                return redirect()->route('front.invoices.show', $invoice)->with('error', $refusal);
            }

            return $gateway->processPayment($invoice, $request);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());

            return redirect()->route('front.invoices.show', $invoice)->with('error', $e->customerMessage());
        }
    }

    /** Closed or outdated while the customer was on the page of the provider, which may have taken the money there. */
    private function returnToUnpayableInvoice(Invoice $invoice, ?Gateway $gateway): RedirectResponse
    {
        $redirect = redirect()->route('front.invoices.show', $invoice);
        try {
            $payment = $this->paymentTaken($invoice, $gateway);
        } catch (\Exception $e) {
            report($e);
            $payment = null;
        }
        if ($payment !== null && $invoice->recordUnappliedPayment($payment['reference'], $payment['amount'] / 100, $payment['currency'])) {
            return $redirect->with('error', __('client.invoices.payment_not_applied'));
        }

        return $invoice->isUnpaid() ? $redirect->with('error', $invoice->refusePayment()) : $redirect;
    }

    private function paymentTaken(Invoice $invoice, ?Gateway $gateway): ?array
    {
        $type = $gateway !== null && $gateway->uuid === $invoice->paymethod ? $gateway->paymentType() : null;

        return $type instanceof AbstractGatewayType ? $type->paymentTakenFor($invoice) : null;
    }

    public function sourceReturn(Request $request, string $gateway)
    {
        try {
            $gateway = Gateway::where('uuid', $gateway)->first();
            abort_if(! $gateway, 404);
            if (method_exists($gateway->paymentType(), 'sourceReturn')) {
                return $gateway->paymentType()->sourceReturn($request);
            }

            return abort(404);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());

            return redirect('/');
        }
    }
}
