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
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceSequenceService;
use App\Services\Billing\InvoiceService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
            && ($this->isDraft() || ($this->canPay() && InvoiceSequenceService::isProforma((string) $this->invoice_number)));
    }

    private function linesOf(Service $service): Collection
    {
        $lines = $this->items->filter(fn (InvoiceItem $item) => ($item->type === 'renewal' && $item->related_id === $service->id)
            || ($item->type === 'upgrade' && $item->relatedType()?->service_id === $service->id));

        return $lines->merge($this->items->whereIn('parent_id', $lines->modelKeys()));
    }

    public function complete(bool $clearBasket = true, bool $allowClosed = false)
    {
        $this->settle($clearBasket, $allowClosed);
        // The team marking an invoice as paid is not a payment.
        if ($this->settledByThisPayment || $allowClosed) {
            return;
        }
        if ($this->status === self::STATUS_PAID || static::whereKey($this->id)->value('status') === self::STATUS_PAID) {
            $this->reportExtraPayment($this->external_id, $this->paymethod);
        } else {
            $this->logIgnoredPayment();
            $this->reportPaymentOfCancelledInvoice($this->external_id, $this->paymethod);
        }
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
        $query = static::where('id', $this->id);
        if ($allowClosed) {
            $query->where('status', '!=', self::STATUS_PAID);
        } else {
            $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_FAILED]);
        }
        // The journal keeps the reference of the payment in the same transaction: a concurrent confirmation is compared with it.
        $this->settledByThisPayment = DB::transaction(function () use ($query, $paidAt, $newInvoiceNumber) {
            $affected = $query->update([
                'status' => self::STATUS_PAID,
                'paid_at' => $paidAt,
                'invoice_number' => $newInvoiceNumber,
            ]);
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

    private function logIgnoredPayment(): void
    {
        logger()->warning('Payment ignored on a closed invoice', ['invoice_id' => $this->id]);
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
