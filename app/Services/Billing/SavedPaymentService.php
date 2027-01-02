<?php

namespace App\Services\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\GatewayTypeInterface;
use App\Contracts\Store\SettlesWithPaymentToCheck;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Exceptions\PaymentRefusedException;
use App\Exceptions\WrongPaymentException;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SavedPaymentService
{
    // Longer than the calls of a gateway can last.
    private const LOCK_SECONDS = 300;

    private const WAIT_SECONDS = 20;

    // Mollie forgets an idempotency key after one hour, Stripe after a day.
    private const ATTEMPT_MINUTES = 55;

    // A bank confirms or refuses a direct debit within a few working days.
    private const CONFIRMATION_DAYS = 14;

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
                if (self::isTakenElsewhere($invoice, $gateway)) {
                    return self::inProgress($invoice, $source);
                }
                // Without an answer to the last request, this gateway is asked what it took before anything else.
                if (! $invoice->hasPaymentTaken() && self::unansweredAttempt($invoice, $source->gateway_uuid) === null && ($refusal = $invoice->refusePayment()) !== null) {
                    throw new PaymentRefusedException($refusal);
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
        if ($payment !== null) {
            self::recordTaken($invoice, $source->gateway_uuid, $payment);
        }

        return new GatewayPayInvoiceResultDTO(true, __('store.checkout.payment_in_progress'), $invoice, $source, pending: true);
    }

    /** Names a payment that the gateway took, on its page or from a saved method, and has yet to confirm. */
    public static function recordTaken(Invoice $invoice, string $gateway, string $payment): void
    {
        $due = DB::transaction(function () use ($invoice, $gateway, $payment) {
            // Whatever closes the invoice holds it too: it either reads this payment or is already done.
            $stored = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
            if ($invoice->logs()->where('status', InvoiceLog::PENDING_INVOICE)->where('context->external_id', $payment)->exists()) {
                return false;
            }
            InvoiceLog::log($invoice, InvoiceLog::PENDING_INVOICE, ['gateway' => $gateway, 'external_id' => $payment]);

            return (bool) $stored?->canPay();
        });
        if ($due) {
            $invoice->closeOtherOrders();
        }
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
    public static function waitsForStaff(Invoice $invoice, bool $held = false): bool
    {
        return $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->when($held)->sharedLock()->get()->contains(fn (InvoiceLog $log) => $log->isPaymentToCheck());
    }

    /** True while a gateway has yet to confirm a payment that it took for this invoice: the one named here, or any of them. */
    public static function isAwaited(Invoice $invoice, ?string $payment = null, bool $held = false): bool
    {
        return self::awaited($invoice, $held)->contains(fn (InvoiceLog $log) => in_array($payment, [null, $log->context['external_id']], true));
    }

    /** The gateway asked now cannot tell what became of this payment: it would take another one. */
    private static function isTakenElsewhere(Invoice $invoice, GatewayTypeInterface $gateway): bool
    {
        return self::awaited($invoice)->contains(fn (InvoiceLog $log) => ! $gateway instanceof SettlesWithPaymentToCheck || $log->context['gateway'] !== $gateway->uuid());
    }

    /** @return Collection<int, InvoiceLog> the payments that a gateway took for this invoice and has yet to confirm */
    private static function awaited(Invoice $invoice, bool $held = false): Collection
    {
        $logs = $invoice->logs()->whereIn('status', [InvoiceLog::PENDING_INVOICE, InvoiceLog::FAILED_INVOICE, InvoiceLog::PAYMENT_LEFT])
            ->where('created_at', '>', now()->subDays(self::CONFIRMATION_DAYS))->when($held)->sharedLock()->get();

        return $logs->filter(fn (InvoiceLog $log) => $log->status === InvoiceLog::PENDING_INVOICE && filled($log->context['external_id'] ?? null)
            && ! $logs->contains(fn (InvoiceLog $end) => $end->id > $log->id && self::ends($end, $log))
            && ! $invoice->alreadyCounted($log->context['gateway'], $log->context['external_id']));
    }

    /** A failure that names no payment is the one of every payment of its gateway. */
    private static function ends(InvoiceLog $end, InvoiceLog $taken): bool
    {
        $payment = $end->context['external_id'] ?? null;

        return $end->status !== InvoiceLog::PENDING_INVOICE && ($end->context['gateway'] ?? null) === $taken->context['gateway']
            && ($payment === $taken->context['external_id'] || $payment === null && $end->status === InvoiceLog::FAILED_INVOICE);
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

    /** True while a gateway may have taken a payment without having answered, for a day at most, like a page left open. */
    public static function waitsForAnswer(Invoice $invoice): bool
    {
        return $invoice->metadata()->where('key', 'like', self::ATTEMPT.'%')->pluck('value')->contains(fn (string $attempt) => (int) $attempt > now()->subDay()->getTimestampMs());
    }

    /** The gateway account that an attempt was made with, null for one written by an earlier version. */
    public static function accountOfAttempt(string $attempt): ?string
    {
        return explode('-', $attempt, 2)[1] ?? null;
    }

    /** The key of a charge: kept until the gateway answers or forgets it, and only for the account that it was first sent to. */
    public static function attempt(Invoice $invoice, string $gateway, bool $expires = true, ?string $account = null): string
    {
        if (self::refusesNewCharge($invoice)) {
            throw new WrongPaymentException(__('store.checkout.wrong_payment'));
        }
        $attempt = self::unansweredAttempt($invoice, $gateway);
        $forgotten = $attempt === null || $expires && (int) $attempt < now()->subMinutes(self::ATTEMPT_MINUTES)->getTimestampMs();
        if ($invoice->items->contains->isOutdated()) {
            $forgotten && self::answered($invoice, $gateway);
            throw new PaymentRefusedException($invoice->refusePayment() ?? __('store.checkout.wrong_payment'));
        }
        if ($forgotten) {
            $attempt = now()->getTimestampMs().($account === null ? '' : '-'.$account);
            $invoice->attachMetadata(self::ATTEMPT.$gateway, $attempt);
        } elseif ($account !== self::accountOfAttempt($attempt)) {
            throw new WrongPaymentException(__('store.checkout.payment_in_progress'));
        }

        return $attempt;
    }

    public static function answered(Invoice $invoice, string $gateway): void
    {
        $invoice->detachMetadata(self::ATTEMPT.$gateway);
    }
}
