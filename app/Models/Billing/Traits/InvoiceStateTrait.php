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

namespace App\Models\Billing\Traits;

use App\Events\Core\CheckoutCompletedEvent;
use App\Events\Core\Invoice\InvoiceCancelled;
use App\Events\Core\Invoice\InvoiceCompleted;
use App\Events\Core\Invoice\InvoiceFailed;
use App\Events\Core\Invoice\InvoiceRefunded;
use App\Exceptions\PaymentRefusedException;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceSequenceService;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

trait InvoiceStateTrait
{
    // True when the last call to settle() paid the invoice, as another payment may have done it.
    private bool $settledByThisPayment = false;

    public function cancel(bool $clearBasket = true)
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_CANCELLED) {
            return;
        }
        DB::transaction(function () {
            $this->returnInstalments();
            $this->status = self::STATUS_CANCELLED;
            $this->save();
            $this->takeBackCredit();
        });
        $this->items->map(function (InvoiceItem $item) {
            $item->cancel();
        });
        $this->clearServiceAssociation();
        $this->clearBasket($clearBasket);
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceCancelled($this));
    }

    /**
     * Takes the lines of a service that ends off this invoice. It closes as a whole when no other line is left,
     * or when its amounts no longer change: issued, numbered for good or partly paid.
     */
    public function withdrawService(Service $service): void
    {
        if (! $this->withdrawLinesOf($service)) {
            if ($this->hasPaymentInProgress()) {
                // Money is on its way at the provider: the invoice stays open and its history says why.
                $this->releaseServices('service_ended', $service);

                return;
            }
            $this->cancel();
        }
    }

    /** False when the invoice is left as it was, for the caller to close it. */
    public function withdrawLinesOf(Service $service): bool
    {
        $withdrawn = DB::transaction(function () use ($service) {
            $stored = static::whereKey($this->id)->lockForUpdate()->first();
            if ($stored === null || ! $stored->canLoseLines()) {
                return false;
            }
            $lines = $stored->linesOf($service);
            if ($lines->isEmpty() || $stored->items->diff($lines)->isEmpty()) {
                return false;
            }
            $lines->each->delete();
            ServiceRenewals::cancelPendingForInvoice($stored->id, $service->id);
            $stored->unsetRelation('items')->recalculate();

            return true;
        });
        if (! $withdrawn) {
            return false;
        }
        $this->refresh();
        // Removing the line detached the stored service: the one in memory may be deleted next and must not close this invoice.
        $service->setAttribute('invoice_id', null)->syncOriginalAttribute('invoice_id')->unsetRelation('invoice');
        // The PDF saved for a pending invoice is served as is: the next one shows the lines left.
        Storage::disk('local')->delete($this->getPdfPath());

        return true;
    }

    private function canLoseLines(): bool
    {
        return ! $this->isElectronicallyLocked()
            && (float) $this->balance <= 0
            && ($this->isDraft() || ($this->isUnpaid() && InvoiceSequenceService::isProforma((string) $this->invoice_number)));
    }

    private function linesOf(Service $service): Collection
    {
        $lines = $this->items->filter(fn (InvoiceItem $item) => ($item->type === 'renewal' && $item->related_id === $service->id)
            || ($item->type === 'upgrade' && $item->relatedType()?->service_id === $service->id));

        return $lines->merge($this->items->whereIn('parent_id', $lines->modelKeys()));
    }

    /**
     * Returns true when this call marked the invoice as paid. A gateway sets the reference and the fees of its payment on
     * the invoice without saving them: they are stored when the payment is applied. A caller that gives the money back
     * otherwise says so with $reversible: staff are only told about money that stays at the payment provider.
     */
    public function complete(bool $clearBasket = true, bool $allowClosed = false, bool $reversible = false): bool
    {
        $this->settle($clearBasket, $allowClosed);
        // The team marking an invoice as paid is not a payment.
        if ($this->settledByThisPayment || $allowClosed) {
            return $this->settledByThisPayment;
        }
        if ($this->status === self::STATUS_PAID || static::whereKey($this->id)->value('status') === self::STATUS_PAID) {
            $this->reportExtraPayment($this->external_id, $this->paymethod);
        } else {
            if (! $reversible) {
                $this->recordUnappliedPayment($this->external_id);
            }
            $this->reportPaymentOfCancelledInvoice($this->external_id, $this->paymethod);
        }

        return false;
    }

    private function settle(bool $clearBasket = true, bool $allowClosed = false): void
    {
        $this->settledByThisPayment = false;
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_PAID || (! $allowClosed && ! $this->canPay())) {
            return;
        }

        // Atomic conditional UPDATE: only the caller that flips the row runs the side effects, and a payment never reopens a closed invoice.
        $paidAt = now();
        $newInvoiceNumber = $this->invoice_number;
        if (InvoiceService::getBillingType() == InvoiceService::PRO_FORMA) {
            $date = $this->created_at->format('Y-m');
            $newInvoiceNumber = Invoice::generateInvoiceNumber($date, false);
        }
        // Written with the status: a payment that is not applied does not replace the reference of the one that was.
        $payment = array_filter(Arr::only($this->getDirty(), ['external_id', 'fees']), fn ($value) => $value !== null);
        $query = static::where('id', $this->id);
        if ($allowClosed) {
            $query->where('status', '!=', self::STATUS_PAID);
        } else {
            // The payment was checked against this copy: a new checkout may have changed the invoice since.
            $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_FAILED])
                ->where('currency', $this->currency)
                ->whereRaw('ABS(total - ?) < 0.006', [round((float) $this->total, 2)]);
        }
        // The journal keeps the reference of the payment in the same transaction: a concurrent confirmation is compared with it.
        $this->settledByThisPayment = DB::transaction(function () use ($query, $paidAt, $newInvoiceNumber, $payment) {
            $affected = $query->update([
                'status' => self::STATUS_PAID,
                'paid_at' => $paidAt,
                'invoice_number' => $newInvoiceNumber,
            ] + $payment);
            if ($affected !== 0) {
                InvoiceLog::log($this, InvoiceLog::PAID_INVOICE, ['gateway' => $this->paymethod, 'external_id' => $this->external_id]);
            }

            return $affected !== 0;
        });
        if (! $this->settledByThisPayment) {
            return;
        }
        $this->refresh();
        ActionLog::log(ActionLog::INVOICE_PAID, self::class, $this->id, current_staff()?->id, auth('web')->id());
        $this->items->map(function (InvoiceItem $item) {
            $item->refunded_at = null;
            $item->uncancel();
        });

        $this->clearBasket($clearBasket);
        $this->issue();
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceCompleted($this));
    }

    public function refund(bool $clearBasket = true)
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_REFUNDED) {
            return;
        }
        $refunded = DB::transaction(function () {
            if (static::withTrashed()->whereKey($this->id)->lockForUpdate()->value('status') === self::STATUS_REFUNDED) {
                return false;
            }
            $this->status = self::STATUS_REFUNDED;
            $this->save();
            $this->takeBackCredit();

            return true;
        });
        if (! $refunded) {
            $this->refresh();

            return;
        }

        $this->items->map(function (InvoiceItem $item) {
            $item->refund();
        });
        $this->clearBasket($clearBasket);
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceRefunded($this));
    }

    public function fail(bool $clearBasket = true)
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_FAILED) {
            return;
        }
        $this->status = self::STATUS_FAILED;
        $this->save();

        $this->items->map(function (InvoiceItem $item) {
            $item->cancel();
        });
        $this->clearBasket($clearBasket);
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceFailed($this));
    }

    /**
     * Records a payment confirmed once the invoice is paid, for the team to give it back. The same payment announced
     * again is not recorded, and the invoice keeps the reference of the payment that settled it.
     */
    public function reportExtraPayment(?string $reference, ?string $gateway): void
    {
        if (blank($reference)) {
            return;
        }
        $settled = InvoiceLog::where('invoice_id', $this->id)->where('status', InvoiceLog::PAID_INVOICE)->latest('id')->first();
        // An invoice paid before its reference went to the journal only has its own.
        $settledBy = $settled ? ($settled->context['external_id'] ?? null) : ($this->wasChanged('external_id') ? $this->getPrevious()['external_id'] : $this->external_id);
        $known = InvoiceLog::where('invoice_id', $this->id)->whereIn('status', [InvoiceLog::EXTRA_PAYMENT, InvoiceLog::PARTIAL_PAYMENT])->get()->pluck('context.external_id')->push($settledBy);
        if ($known->contains($reference)) {
            return;
        }
        InvoiceLog::log($this, InvoiceLog::EXTRA_PAYMENT, ['gateway' => $gateway, 'external_id' => $reference]);
        logger()->warning('Another payment was received on a paid invoice', ['invoice_id' => $this->id, 'gateway' => $gateway, 'external_id' => $reference]);
        if (filled($settledBy)) {
            static::whereKey($this->id)->update(['external_id' => $settledBy]);
        }
    }

    /**
     * Records a payment lower than the amount due: the invoice stays open for the rest. False when this payment is not one, or is recorded already.
     */
    public function recordPartialPayment(string $reference, float $amount, string $gateway): bool
    {
        return DB::transaction(function () use ($reference, $amount, $gateway) {
            static::whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();
            if ($amount > 0) {
                $this->reportPaymentOfCancelledInvoice($reference, $gateway, ['amount' => $this->journalAmount($amount)]);
            }
            if (! $this->canPay() || $amount <= 0 || $amount >= $this->amountDue() || $this->hasPartialPayment($reference)) {
                return false;
            }
            $this->addInstalment($amount);
            InvoiceLog::log($this, InvoiceLog::PARTIAL_PAYMENT, ['gateway' => $gateway, 'external_id' => $reference, 'amount' => $this->journalAmount($amount)]);

            return true;
        });
    }

    /**
     * Gives back, once, what was paid on an invoice that closes unpaid: the balance of the customer is credited, and the
     * team is told about the payments it has to give back at the gateway. A paid invoice is given back by a credit note.
     *
     * @return float the amount credited to the customer
     */
    public function returnInstalments(): float
    {
        return DB::transaction(function () {
            $stored = static::withTrashed()->whereKey($this->id)->lockForUpdate()->first();
            if ($stored === null || $stored->balance_returned_at !== null || (float) $stored->balance <= 0 || in_array($stored->status, [self::STATUS_PAID, self::STATUS_REFUNDED], true)) {
                return 0.0;
            }
            $customer = Customer::whereKey($stored->customer_id)->lockForUpdate()->first();
            $amount = $customer === null ? 0.0 : $stored->instalmentToReturn();
            $reported = $stored->reportPaymentsToGiveBack();
            if ($amount <= 0 && ! $reported) {
                return 0.0;
            }
            $this->forceFill([
                'balance' => round((float) $stored->balance - $amount, 2),
                'paid_from_balance' => $amount,
                'balance_returned_at' => now(),
            ] + ($stored->issued_at === null ? ['total' => round((float) $stored->total + $amount, 2)] : []))->save();
            if ($amount > 0) {
                $customer->addFund($amount, __('client.invoices.balance.returned', ['number' => $stored->identifier()]));
                InvoiceLog::log($this, InvoiceLog::BALANCE_RETURNED, ['amount' => $this->journalAmount($amount)]);
            }

            return $amount;
        });
    }

    /**
     * What closing this invoice takes back from the balance of the customer, and what was already spent, for the credit it has given.
     *
     * @return array{0: float, 1: float}
     */
    public function creditToTakeBack(?Customer $customer = null): array
    {
        $given = round((float) $this->givenCreditLines()->sum('unit_price_ht'), 2);
        $taken = min($given, max(0.0, (float) ($customer ?? $this->customer)?->balance));

        return [$taken, round($given - $taken, 2)];
    }

    // A credit line taken back is no longer delivered: it is taken once, and given again if the invoice is paid again.
    private function takeBackCredit(): void
    {
        $lines = $this->givenCreditLines()->lockForUpdate()->get();
        if ($lines->isEmpty()) {
            return;
        }
        $customer = Customer::whereKey($this->customer_id)->lockForUpdate()->first();
        [$taken, $missing] = $this->creditToTakeBack($customer);
        if ($taken > 0 && ! $customer->tryDeductBalance($taken, __('client.invoices.balance.taken_back', ['number' => $this->identifier()]))) {
            throw new \LogicException('The balance of the customer changed while the credit of the invoice was taken back.');
        }
        $lines->each->update(['delivered_at' => null]);
        $this->unsetRelation('items');
        InvoiceLog::log($this, InvoiceLog::CREDIT_TAKEN_BACK, ['amount' => $this->journalAmount($taken), 'missing' => $this->journalAmount($missing)]);
        if ($missing > 0) {
            logger()->warning('The credit of a closed invoice was already spent', ['invoice_id' => $this->id, 'missing' => $this->journalAmount($missing)]);
        }
    }

    private function givenCreditLines(): HasMany
    {
        return $this->items()->where('type', 'add_fund')->whereNotNull('delivered_at');
    }

    // Staff can lower the balance of an invoice after giving money back by hand, or raise it for a payment made elsewhere.
    public function instalmentToReturn(): float
    {
        $received = InvoiceLog::where('invoice_id', $this->id)->where('status', InvoiceLog::PARTIAL_PAYMENT)->get()->sum(fn (InvoiceLog $log) => (float) $log->context['amount']);

        return max(0.0, round(min($this->paidFromBalance(), (float) $this->balance - $received), 2));
    }

    // Recorded on the invoice since this version; the journal of the customer tells it for the instalments made before.
    public function paidFromBalance(): float
    {
        if ($this->paid_from_balance !== null || (float) $this->balance <= 0) {
            return (float) $this->paid_from_balance;
        }

        return round(ActionLog::where('action', ActionLog::BALANCE_CHANGED)
            ->where('model', Customer::class)
            ->where('model_id', (string) $this->customer_id)
            ->where('payload->reason', 'like', '% '.self::INSTALMENT_REASON.$this->id)
            ->with('entries')
            ->get()
            ->flatMap->entries
            ->where('attribute', 'balance')
            ->sum(fn ($entry) => (float) $entry->old_value - (float) $entry->new_value), 2);
    }

    private function reportPaymentsToGiveBack(): bool
    {
        $logs = InvoiceLog::where('invoice_id', $this->id)->whereIn('status', [InvoiceLog::PARTIAL_PAYMENT, InvoiceLog::EXTRA_PAYMENT])->get()->groupBy('status');
        $known = $logs->get(InvoiceLog::EXTRA_PAYMENT, collect())->pluck('context.external_id');
        $payments = $logs->get(InvoiceLog::PARTIAL_PAYMENT, collect())->pluck('context')->reject(fn (array $payment) => $known->contains($payment['external_id']));
        foreach ($payments as $payment) {
            InvoiceLog::log($this, InvoiceLog::EXTRA_PAYMENT, $payment);
            logger()->warning('A payment has to be given back on a cancelled invoice', ['invoice_id' => $this->id] + $payment);
        }

        return $payments->isNotEmpty();
    }

    private function journalAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '').' '.$this->currency;
    }

    public function hasPartialPayment(string $reference): bool
    {
        return InvoiceLog::where('invoice_id', $this->id)->where('status', InvoiceLog::PARTIAL_PAYMENT)->get()->pluck('context.external_id')->contains($reference);
    }

    /** A line was priced for a service that has been renewed, upgraded or ended since. */
    public function isOutdated(): bool
    {
        return $this->items->contains(fn (InvoiceItem $item) => $item->isOutdated());
    }

    /**
     * To call before any payment starts. Returns what to tell the customer when it is refused, null when it can go on.
     * The services of an outdated invoice are released at that moment, so that the next renewal can be created.
     */
    public function refusePayment(): ?string
    {
        if (! $this->isUnpaid()) {
            return __('client.invoices.invoice_not_payable');
        }
        if ($this->isOutdated()) {
            $this->releaseServices('payment_refused');

            return __('client.invoices.outdated');
        }
        try {
            // Only an upgrade waits. A renewal never does: keeping the service running comes first, and the money of an
            // upgrade that it puts out of date goes back to the balance or is written in the history.
            foreach ($this->upgradedServices() as $service) {
                ServiceService::refuseWhileBeingPaid($service, $this);
            }
        } catch (PaymentRefusedException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** @return Collection<int, Service> */
    private function upgradedServices(): Collection
    {
        $upgrades = Upgrade::whereIn('id', $this->items->where('type', 'upgrade')->pluck('related_id'))->pluck('service_id');

        return Service::whereIn('id', $upgrades)->get();
    }

    /** Lines of another service, or anything else sold with it. The options of a line belong to it. */
    public function concernsMoreThan(Service $service): bool
    {
        return $this->items->contains(fn (InvoiceItem $item) => $item->parent_id === null && match ($item->type) {
            'renewal' => $item->related_id !== $service->id,
            'upgrade' => (int) Upgrade::whereKey($item->related_id)->value('service_id') !== $service->id,
            default => true,
        });
    }

    /** Money is already on this invoice, or on its way: it is never cancelled behind the back of the customer. */
    public function isBeingPaid(): bool
    {
        return round((float) $this->balance, 2) > 0 || $this->hasPaymentInProgress();
    }

    /** For a gateway that takes days to confirm a payment (direct debit...). A new attempt replaces the former one. */
    public function markPaymentInProgress(string $reference): void
    {
        $this->attachMetadata(self::PAYMENT_IN_PROGRESS, $reference);
    }

    /** The provider says that this payment failed. */
    public function clearPaymentInProgress(string $reference): void
    {
        if ($this->getMetadata(self::PAYMENT_IN_PROGRESS) === $reference) {
            $this->detachMetadata(self::PAYMENT_IN_PROGRESS);
        }
    }

    /** The answer of a provider can get lost: after some days the payment no longer counts. canPay() still decides if it arrives. */
    public function hasPaymentInProgress(): bool
    {
        return $this->metadata()->where('key', self::PAYMENT_IN_PROGRESS)->where('updated_at', '>=', now()->subDays(self::PAYMENT_IN_PROGRESS_DAYS))->exists();
    }

    /**
     * Cancels the unpaid invoice of a service that has been paid otherwise or has ended, and says why in its history.
     * With other lines on it or a payment on its way it stays open for staff, and its other services get their own renewals.
     */
    public function closeFor(Service $service, string $reason): void
    {
        DB::transaction(function () use ($service, $reason) {
            // Locked first: a payment confirmed at the same moment is never turned into a cancellation.
            $invoice = static::whereKey($this->id)->lockForUpdate()->first();
            if (! $invoice?->isUnpaid() && ! $invoice?->isDraft()) {
                return;
            }
            $foreignInstalment = round((float) $invoice->balance, 2) > 0 && ! $invoice->canPayWithBalance();
            $kept = $invoice->hasPaymentInProgress() || $foreignInstalment || $invoice->concernsMoreThan($service);
            if ($kept && $invoice->canPay()) {
                // The renewal of a service that only ends later, among other lines: nothing is out of date yet.
                return;
            }
            $invoice->releaseServices($reason, $service);
            if (! $kept) {
                $invoice->cancelUnpaid(false);
            }
        });
    }

    /** Gives back to the balance of the customer what was already paid with it. */
    public function cancelUnpaid(bool $clearBasket = true): void
    {
        DB::transaction(function () use ($clearBasket) {
            $invoice = static::whereKey($this->id)->lockForUpdate()->first();
            if (! $invoice?->isUnpaid() && ! $invoice?->isDraft()) {
                return;
            }
            // cancel() returns what was paid from the balance and traces it in the history of the invoice.
            $invoice->cancel($clearBasket);
        });
        $this->refresh();
    }

    /** The services can be invoiced again without waiting for this invoice. Its history says why, once per reason. */
    private function releaseServices(string $reason, ?Service $service = null): void
    {
        $this->clearServiceAssociation();
        ServiceRenewals::cancelPendingForInvoice($this->id);
        $known = InvoiceLog::where('invoice_id', $this->id)->where('status', InvoiceLog::OUTDATED_INVOICE)->get()
            ->contains(fn (InvoiceLog $log) => $reason === 'payment_refused' || ($log->context['reason'] ?? null) === $reason);
        if (! $known) {
            InvoiceLog::log($this, InvoiceLog::OUTDATED_INVOICE, ['reason' => $reason, 'service_id' => $service?->id]);
        }
    }

    /**
     * To call by every gateway that finds a payment and does not apply it: the provider has the money, so staff must find
     * it in the history of the invoice, once per payment. Returns false when it is the payment that settled the invoice.
     */
    public function recordUnappliedPayment(?string $reference, ?float $paid = null, ?string $currency = null, ?string $gateway = null): bool
    {
        $current = static::withTrashed()->find($this->id) ?? $this;
        $own = (string) $current->external_id === (string) $reference;
        if ($own && $current->status === self::STATUS_PAID) {
            return false;
        }
        $context = ['gateway' => $gateway ?? $this->paymethod, 'external_id' => $reference, 'paid' => $paid ?? (float) $this->total, 'currency' => strtoupper($currency ?? (string) $this->currency)];
        logger()->warning('Payment received and not applied to its invoice', ['invoice_id' => $this->id, 'status' => $current->status] + $context);
        if ($own && $current->status === self::STATUS_REFUNDED) {
            return false;
        }
        $events = [InvoiceLog::PAYMENT_IGNORED, InvoiceLog::PAYMENT_MISMATCH];
        $known = InvoiceLog::where('invoice_id', $this->id)->whereIn('status', $events)->get()
            ->contains(fn (InvoiceLog $log) => ($log->context['external_id'] ?? null) === $reference);
        if (! $known) {
            // Still payable: it is the amount that is not the one of the invoice.
            InvoiceLog::log($this, $current->canPay() ? InvoiceLog::PAYMENT_MISMATCH : InvoiceLog::PAYMENT_IGNORED, $context);
        }

        return true;
    }

    // The customer was still on the page of the gateway when the invoice was cancelled.
    private function reportPaymentOfCancelledInvoice(?string $reference, ?string $gateway, array $context = []): void
    {
        if (blank($reference) || static::whereKey($this->id)->value('status') !== self::STATUS_CANCELLED) {
            return;
        }
        $known = InvoiceLog::where('invoice_id', $this->id)->whereIn('status', [InvoiceLog::PAID_INVOICE, InvoiceLog::EXTRA_PAYMENT])->get()->pluck('context.external_id');
        if ($known->contains($reference)) {
            return;
        }
        InvoiceLog::log($this, InvoiceLog::EXTRA_PAYMENT, ['gateway' => $gateway, 'external_id' => $reference] + $context);
    }

    private function clearBasket(bool $clearBasket = true)
    {
        if ($clearBasket) {
            if ($this->getMetadata('basket') !== null) {
                $basket = Basket::find($this->getMetadata('basket') ?? Basket::getBasket());
                if ($basket->completed_at !== null) {
                    return;
                }
                if ($this->status === self::STATUS_PAID) {
                    ActionLog::log(ActionLog::BASKET_COMPLETED, get_class($basket), $basket->id, null, $this->user_id, ['invoice' => $this->invoice_number, 'amount' => formatted_price($this->total, $this->currency), 'currency' => $this->currency, 'amount_decimal' => $this->total]);
                    event(new CheckoutCompletedEvent($basket, $this));
                }
                $basket->clear(true);
            }
        }
    }
}
