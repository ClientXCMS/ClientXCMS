<?php

namespace App\Services\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\GatewayTypeInterface;
use App\Contracts\Store\SettlesWithPaymentToCheck;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SavedPaymentService
{
    // Longer than the calls of a gateway can last.
    private const LOCK_SECONDS = 300;

    private const WAIT_SECONDS = 20;

    // Mollie forgets an idempotency key after one hour, Stripe after a day.
    private const ATTEMPT_MINUTES = 55;

    private const ATTEMPT = 'saved_payment_attempt_';

    /** @var array<int, true> the invoices that only a payment already received can settle for now */
    private static array $withoutNewCharge = [];

    /** Charges a saved payment method, one request at a time for an invoice: the next one finds the invoice as the first one left it. */
    public static function charge(Invoice $invoice, GatewayTypeInterface $gateway, PaymentMethodSourceDTO $source): GatewayPayInvoiceResultDTO
    {
        try {
            return Cache::lock('saved-payment:'.$invoice->id, self::LOCK_SECONDS)->block(self::WAIT_SECONDS, function () use ($invoice, $gateway, $source) {
                if (! $invoice->refresh()->canPay()) {
                    if (isset(self::$withoutNewCharge[$invoice->id])) {
                        return self::toCheck($invoice, $source);
                    }
                    throw new WrongPaymentException($invoice->notPayableMessage());
                }
                if (! $gateway instanceof SettlesWithPaymentToCheck && self::refusesNewCharge($invoice)) {
                    return self::toCheck($invoice, $source);
                }

                return self::pay($invoice, $gateway, $source);
            });
        } catch (LockTimeoutException) {
            return self::inProgress($invoice, $source);
        }
    }

    /** For an invoice that was waiting for staff when it was chosen: even when they check its payment meanwhile, nothing new is charged and nothing is refused. */
    public static function settleWithPaymentToCheck(Invoice $invoice, GatewayTypeInterface $gateway, PaymentMethodSourceDTO $source): GatewayPayInvoiceResultDTO
    {
        self::$withoutNewCharge[$invoice->id] = true;
        try {
            return self::charge($invoice, $gateway, $source);
        } finally {
            unset(self::$withoutNewCharge[$invoice->id]);
        }
    }

    /** The invoice names the saved method before the charge, so that it is stored together with the payment. */
    private static function pay(Invoice $invoice, GatewayTypeInterface $gateway, PaymentMethodSourceDTO $source): GatewayPayInvoiceResultDTO
    {
        $previous = $invoice->only('paymethod', 'payment_method_id');
        $invoice->fill(['paymethod' => $source->gateway_uuid, 'payment_method_id' => $source->id]);
        $success = false;
        try {
            $result = $gateway->payInvoice($invoice, $source);
            $success = $result->success;

            return $success || ! self::waitsForStaff($invoice) ? $result : self::toCheck($invoice, $source);
        } catch (WrongPaymentException $e) {
            return self::refusesNewCharge($invoice) ? self::toCheck($invoice, $source) : throw $e;
        } finally {
            if ($success && ! $invoice->canPay()) {
                // Settled by this charge: a gateway can name its payment afterwards.
                $invoice->save();
            } else {
                self::store($invoice->fill($success ? [] : $previous));
            }
        }
    }

    /** An invoice paid or closed during the charge keeps the payment method that it names. */
    private static function store(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            if (Invoice::whereKey($invoice->id)->lockForUpdate()->first()?->canPay()) {
                $invoice->save();
            }
        });
    }

    /** What the gateway answers for a payment that it took and did not confirm yet. */
    public static function inProgress(Invoice $invoice, PaymentMethodSourceDTO $source, ?string $payment = null): GatewayPayInvoiceResultDTO
    {
        if ($payment !== null && $invoice->logs()->where('status', InvoiceLog::PENDING_INVOICE)->where('context->external_id', $payment)->doesntExist()) {
            InvoiceLog::log($invoice, InvoiceLog::PENDING_INVOICE, ['gateway' => $source->gateway_uuid, 'external_id' => $payment]);
        }

        return new GatewayPayInvoiceResultDTO(true, __('store.checkout.payment_in_progress'), $invoice, $source, pending: true);
    }

    /** What the payer reads while staff check a payment received for the invoice. */
    private static function toCheck(Invoice $invoice, PaymentMethodSourceDTO $source): GatewayPayInvoiceResultDTO
    {
        return new GatewayPayInvoiceResultDTO(false, __('store.checkout.payment_to_check'), $invoice, $source);
    }

    /** The payment to read before another charge: one that waits for staff, else the last one that the gateway had yet to confirm. */
    public static function paymentToFollow(Invoice $invoice, string $gateway): ?string
    {
        return $invoice->logs()->whereIn('status', [InvoiceLog::PENDING_INVOICE, ...InvoiceLog::PAYMENTS_TO_CHECK])->where('context->gateway', $gateway)->latest('id')->get()
            ->sortBy(fn (InvoiceLog $log) => $log->status === InvoiceLog::PENDING_INVOICE)->pluck('context.external_id')->filter()
            ->first(fn (string $payment) => ! $invoice->alreadyCounted($gateway, $payment));
    }

    /** True while staff have to check a payment received for this invoice, by any gateway. */
    public static function waitsForStaff(Invoice $invoice): bool
    {
        return $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->get()->contains(fn (InvoiceLog $log) => $log->isPaymentToCheck());
    }

    private static function refusesNewCharge(Invoice $invoice): bool
    {
        return isset(self::$withoutNewCharge[$invoice->id]) || self::waitsForStaff($invoice);
    }

    /** Staff dealt with this payment: it no longer holds back another charge. */
    public static function wasChecked(Invoice $invoice, string $payment): bool
    {
        return $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->where('context->external_id', $payment)->whereNotNull('context->checked_at')->exists();
    }

    /** The charge that a gateway did not answer, as the time it was asked at in milliseconds. */
    public static function unansweredAttempt(Invoice $invoice, string $gateway): ?string
    {
        return $invoice->metadata()->where('key', self::ATTEMPT.$gateway)->value('value');
    }

    /** The customer whose saved method pays: a sub-user can pay the invoice of the owner. */
    public static function payer(Invoice $invoice, int $customer): Customer
    {
        return ($customer === (int) $invoice->customer_id ? null : Customer::withTrashed()->find($customer)) ?? $invoice->customer;
    }

    /** The customer of the charge that a gateway did not answer: its payment is kept with theirs. Null once they are deleted for good. */
    public static function payerOfAttempt(Invoice $invoice, string $attempt): ?Customer
    {
        $payer = explode('-', $attempt)[1] ?? null;

        return $payer === null ? $invoice->customer : Customer::withTrashed()->find((int) $payer);
    }

    /** The key of a charge changes once the gateway answered: until then, the same key cannot charge twice. It expires with the memory of the gateway, unless that one tells of a key that it already took. No charge starts while a payment waits for staff, nor with the key of another payer: the attempt names the one who is not the customer of the invoice. */
    public static function attempt(Invoice $invoice, string $gateway, bool $expires = true, ?Customer $payer = null): string
    {
        if (self::refusesNewCharge($invoice)) {
            throw new WrongPaymentException(__('store.checkout.wrong_payment'));
        }
        $attempt = self::unansweredAttempt($invoice, $gateway);
        if ($attempt === null || $expires && (int) $attempt < now()->subMinutes(self::ATTEMPT_MINUTES)->getTimestampMs()) {
            $attempt = now()->getTimestampMs().($payer === null || $payer->is($invoice->customer) ? '' : '-'.$payer->id);
            $invoice->attachMetadata(self::ATTEMPT.$gateway, $attempt);
        } elseif ($payer?->isNot(self::payerOfAttempt($invoice, $attempt))) {
            throw new WrongPaymentException(__('store.checkout.payment_in_progress'));
        }

        return $attempt;
    }

    public static function answered(Invoice $invoice, string $gateway): void
    {
        $invoice->detachMetadata(self::ATTEMPT.$gateway);
    }
}
