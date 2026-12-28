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

use App\Core\Gateway\BalanceType;
use App\Core\Gateway\SquareType;
use App\Core\Gateway\StancerType;
use App\Core\Gateway\SumUpType;
use App\Exceptions\WrongPaymentException;
use App\Http\Controllers\Controller;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PaymentGatewayController extends Controller
{
    private const WITHOUT_NOTIFICATION = [SumUpType::UUID, SquareType::UUID, StancerType::UUID];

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

    public function cancel(Invoice $invoice, string $gateway)
    {
        abort_unless(auth('web')->user()->hasInvoicePermission($invoice, 'invoice.pay'), 403);

        if (! $invoice->canPay()) {
            return redirect()->route('front.invoices.show', $invoice);
        }
        if (Gateway::where('uuid', $gateway)->exists()) {
            $invoice->recordPaymentLeft($gateway);
        }

        return redirect()->route('front.invoices.show', $invoice)->with('warning', __('store.checkout.payment_not_completed'));
    }

    public function return(Request $request, Invoice $invoice, string $gateway)
    {
        abort_unless(auth('web')->user()->hasInvoicePermission($invoice, 'invoice.pay'), 403);
        $type = Gateway::where('uuid', $gateway)->first();
        // The balance is debited by this page: the other gateways name a payment, which counts once.
        $debited = $gateway === BalanceType::UUID && $invoice->wasSettledBy($gateway, $invoice->external_id);
        $payable = $invoice->canPay() && ! $debited;
        abort_if($payable && ! $type, 404);
        $accepted = $payable && $invoice->paymethod === $gateway && ($type->status !== 'hidden' || $gateway === 'none');
        $belowMinimum = $accepted && $type->minimal_amount > 0 && $invoice->total < $type->minimal_amount;
        if ($type && in_array($gateway, self::WITHOUT_NOTIFICATION, true)) {
            $this->tellLatePayments($invoice, $type, $request, $accepted && ! $belowMinimum ? $invoice->external_id : null);
        }
        if ($belowMinimum) {
            return redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.minimal_amount'));
        }
        try {
            return $accepted ? $type->processPayment($invoice, $request) : redirect()->route('front.invoices.show', $invoice);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());

            return redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.wrong_payment'));
        }
    }

    /** The return of the payer is the only time to learn that a page was paid after the invoice stopped waiting for it. */
    private function tellLatePayments(Invoice $invoice, Gateway $gateway, Request $request, ?string $expected): void
    {
        foreach ($invoice->openedPayments($gateway->uuid)->reject(fn (string $reference) => $reference === $expected) as $reference) {
            // Closed in memory only: the gateway writes the payment in the history and leaves the invoice as it is.
            $closed = Invoice::findOrFail($invoice->id)->forceFill(['status' => Invoice::STATUS_CANCELLED, 'paymethod' => $gateway->uuid, 'external_id' => $reference]);
            rescue(fn () => $gateway->processPayment($closed, $request));
            // The message of the gateway speaks of an invoice to pay.
            $request->session()->forget(['success', 'error', 'warning']);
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
