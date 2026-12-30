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
use App\Services\Billing\SavedPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PaymentGatewayController extends Controller
{
    private const WITHOUT_NOTIFICATION = [SumUpType::UUID, SquareType::UUID, StancerType::UUID];

    private const NOTICES = ['success', 'error', 'warning'];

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
        $payable = $invoice->canPay() && ! $invoice->trashed() && ! $debited;
        abort_if($payable && ! $type, 404);
        $accepted = $payable && $invoice->paymethod === $gateway && ($type->status !== 'hidden' || $gateway === 'none');
        $belowMinimum = $accepted && $type->minimal_amount > 0 && $invoice->total < $type->minimal_amount;
        $settled = $type && in_array($gateway, self::WITHOUT_NOTIFICATION, true)
            && $this->settledByEarlierPage($invoice, $type, $request, $accepted && ! $belowMinimum ? $invoice->external_id : null);
        abort_if($invoice->trashed(), 404);
        $page = redirect()->route('front.invoices.show', $invoice);
        if ($belowMinimum && ! $settled) {
            return $page->with('error', __('store.checkout.minimal_amount'));
        }
        try {
            $response = $accepted && ! $belowMinimum ? $type->processPayment($invoice, $request) : $page;
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());
            $response = $page->with('error', __('store.checkout.wrong_payment'));
        }
        if ($settled) {
            // The message of the gateway speaks of the last page only.
            $request->session()->forget(self::NOTICES);

            return $page->with('success', __('store.checkout.success'));
        }
        // Every gateway answers with the same words, even when it received a payment that staff have to check.
        if ($request->session()->get('error') === __('store.checkout.wrong_payment') && SavedPaymentService::waitsForStaff($invoice)) {
            $request->session()->flash('error', __('store.checkout.payment_to_check'));
        }

        return $response;
    }

    /** The return of the payer is the only time to learn that a page was paid after the invoice stopped waiting for it. */
    private function settledByEarlierPage(Invoice $invoice, Gateway $gateway, Request $request, ?string $expected): bool
    {
        foreach ($invoice->openedPayments($gateway->uuid)->reject(fn (string $reference) => $reference === $expected) as $reference) {
            // Named in memory only: the payment is stored with the invoice that it settles.
            $earlier = Invoice::withTrashed()->findOrFail($invoice->id)->forceFill(['paymethod' => $gateway->uuid, 'external_id' => $reference]);
            rescue(fn () => $gateway->processPayment($earlier, $request));
            $request->session()->forget(self::NOTICES);
        }

        return $invoice->canPay() && $invoice->fresh()->status === Invoice::STATUS_PAID;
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
