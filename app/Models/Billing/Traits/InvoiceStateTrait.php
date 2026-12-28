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

use App\Core\Gateway\BalanceType;
use App\Core\Gateway\NoneGatewayType;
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
use App\Models\Billing\PaymentTransaction;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceSequenceService;
use App\Services\Billing\SavedPaymentService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

trait InvoiceStateTrait
{
    /** The line that this instance wrote in the history when it settled the invoice. */
    protected ?InvoiceLog $settlement = null;

    public function cancel(bool $clearBasket = true)
    {
        if ($this->status !== self::STATUS_CANCELLED) {
            $this->cancelWithBalance(null, $clearBasket);
        }
    }

    /** For the team, who can set in the same form the balance that the cancellation gives back. False when the invoice was paid, refunded or cancelled since this copy was read: nothing is written then. */
    public function cancelWithBalance(?float $balance, bool $clearBasket = true): bool
    {
        $cancelled = $this->holdingServices(function () use ($balance) {
            if (! $this->closeAsCancelled($balance)) {
                return false;
            }
            // Here, as a renewal that waits for the service links it to its own invoice next.
            $this->clearServiceAssociation();

            return true;
        });
        $cancelled ? $this->afterCancellation($clearBasket) : $this->refresh();

        return $cancelled;
    }

    /** Runs in a transaction that holds the services of this invoice. The creation of a renewal takes the service, then its invoice: whatever closes the invoice takes them in the same order, so that one waits for the other. */
    public function holdingServices(\Closure $change): mixed
    {
        // Read before the transaction, which must only see what is stored once it holds its locks.
        $services = Service::where('invoice_id', $this->id)->pluck('id')->merge(ServiceRenewals::where('invoice_id', $this->id)->pluck('service_id'));

        return DB::transaction(function () use ($services, $change) {
            Service::whereKey($services->unique())->orderBy('id')->lockForUpdate()->pluck('id');

            return $change();
        });
    }

    private function closeAsCancelled(?float $balance): bool
    {
        $stored = static::withTrashed()->whereKey($this->id)->lockForUpdate()->value('status');
        // A payment confirmed or refunded since this copy was read is kept, and a closed invoice is not closed twice.
        if ($stored === self::STATUS_CANCELLED || ($stored !== $this->status && in_array($stored, [self::STATUS_PAID, self::STATUS_REFUNDED], true))) {
            return false;
        }
        if ($balance !== null) {
            $this->update(['balance' => $balance]);
        }
        $this->returnInstalments();
        $this->status = self::STATUS_CANCELLED;
        $this->save();

        return true;
    }

    private function afterCancellation(bool $clearBasket): void
    {
        $this->items->map(function (InvoiceItem $item) {
            $item->cancel();
        });
        $this->clearBasket($clearBasket);
        if ($this->issued_at === null) {
            $this->generatePdf(true);
        }
        event(new InvoiceCancelled($this));
    }

    /** Closes this invoice while it waits for a payment, leaves a paid one as it is: the stored state decides, as a payment can be confirmed meanwhile. */
    public function cancelUnlessPaid(): void
    {
        $this->holdingServices(function () {
            $stored = static::whereKey($this->id)->lockForUpdate()->first();
            if ($stored?->isDraft() || $stored?->canPay()) {
                $stored->cancel();
            }
        });
        $this->refresh();
    }

    /** Same rule for a payment that did not go through, unless the invoice already waits for another one. */
    public function failUnlessPaid(): void
    {
        $this->holdingServices(function () {
            $stored = static::whereKey($this->id)->lockForUpdate()->first();
            if ($stored?->waitsFor($this->paymethod, $this->external_id)) {
                $stored->fail();
            }
        });
        $this->refresh();
    }

    /**
     * Closes this unpaid invoice, as the period of the service it bills was paid on another one.
     * It stays open when it bills anything else, or when a part of it was paid another way.
     */
    public function closeForPeriodPaidOn(Invoice $paid, Service $service): void
    {
        if (! $this->canCloseFor($service)) {
            return;
        }
        $this->attachMetadata(self::PERIOD_PAID_ON, $paid->id);
        $this->cancel();
    }

    /** Closes this unpaid invoice, unless it bills anything else than this service. True once closed. */
    public function closeFor(Service $service): bool
    {
        if (! $this->canCloseFor($service)) {
            return false;
        }
        $this->cancel();

        return $this->status === self::STATUS_CANCELLED;
    }

    /** Closes this unpaid invoice, as a newer one takes its place. It stays open while it is being paid: that payment would be lost. */
    public function closeReplacedBy(Invoice $invoice, Service $service): void
    {
        if (! $this->isBeingPaid() && $this->closeFor($service)) {
            $this->markReplacedBy($invoice);
        }
    }

    public function markReplacedBy(Invoice $invoice): void
    {
        $this->attachMetadata(self::REPLACED_BY, $invoice->id);
    }

    /** Closes this unpaid upgrade, as another one changed the product its price was worked out from. */
    public function closeOutdatedBy(Upgrade $upgrade, Service $service): void
    {
        if ($this->closeFor($service)) {
            $this->attachMetadata(self::OUTDATED_BY, $upgrade->id);
        }
    }

    /** True while a payment asked for can still settle this invoice: a provider was asked to take it, which it can confirm days later, or staff check it. The balance answers at once. */
    private function isBeingPaid(): bool
    {
        $last = $this->logs()->whereIn('status', [InvoiceLog::PAY_INVOICE, InvoiceLog::FAILED_INVOICE, InvoiceLog::PAYMENT_LEFT])->latest('id')->first();

        return SavedPaymentService::isAwaited($this) || SavedPaymentService::waitsForStaff($this)
            || ($last?->status === InvoiceLog::PAY_INVOICE && ! in_array($last->context['gateway'] ?? null, [BalanceType::UUID, NoneGatewayType::UUID], true));
    }

    /** False when it bills anything else than this service, or when a part of it was paid another way. */
    private function canCloseFor(Service $service): bool
    {
        return ! $this->billsMoreThan($service) && $this->instalmentToReturn() >= (float) $this->balance;
    }

    private function billsMoreThan(Service $service): bool
    {
        return $this->items->whereNull('parent_id')->contains(fn (InvoiceItem $item) => match ($item->type) {
            'renewal' => $item->related_id !== $service->id,
            'upgrade' => $service->upgrades()->whereKey($item->related_id)->doesntExist(),
            default => true,
        });
    }

    /** Gives back, once, what the customer paid from the balance on this invoice that closes unpaid. A paid invoice is given back by a credit note. */
    public function returnInstalments(): void
    {
        DB::transaction(function () {
            $stored = static::whereKey($this->id)->lockForUpdate()->first();
            $customer = Customer::whereKey($stored?->customer_id)->lockForUpdate()->first();
            if ($customer === null || in_array($stored->status, [self::STATUS_PAID, self::STATUS_REFUNDED, self::STATUS_CANCELLED], true)) {
                return;
            }
            $amount = $stored->instalmentToReturn();
            if ($amount > 0) {
                // The reason ends like the one of the payment, so that the history adds up to what is still on the invoice.
                $customer->addFund($amount, __('client.invoices.balance.returned', ['number' => $stored->identifier()]).' - '.self::INSTALMENT_REASON.$this->id);
                $stored->balance = round((float) $stored->balance - $amount, 2);
                // The amounts of an issued invoice are final.
                $stored->total = $stored->isElectronicallyLocked() ? $stored->total : round((float) $stored->total + $amount, 2);
                $stored->save();
            }
            $this->forceFill($stored->only('balance', 'total'))->syncOriginalAttributes(['balance', 'total']);
        });
    }

    /** Staff or a quote can also set the balance of an invoice: only what the customer paid is theirs. */
    private function instalmentToReturn(): float
    {
        return max(0.0, min($this->paidFromBalance(), (float) $this->balance));
    }

    /** What the customer paid on this invoice with the balance and did not get back, as their history tells it. */
    private function paidFromBalance(): float
    {
        return round((float) ActionLog::where('action', ActionLog::BALANCE_CHANGED)
            ->where('model', Customer::class)->where('model_id', (string) $this->customer_id)
            ->where('payload->reason', 'like', '% '.self::INSTALMENT_REASON.$this->id)
            ->with('entries')->get()->flatMap->entries->where('attribute', 'balance')
            ->sum(fn ($entry) => (float) $entry->old_value - (float) $entry->new_value), 2);
    }

    /** Why another invoice or an upgrade closed this one, null when nothing did. */
    public function closingReason(): ?string
    {
        $upgrade = $this->items->contains('type', 'upgrade');

        return match (true) {
            $this->status !== self::STATUS_CANCELLED => null,
            $this->getMetadata(self::PERIOD_PAID_ON) !== null => __($upgrade ? 'client.invoices.period_already_paid_upgrade' : 'client.invoices.period_already_paid'),
            $this->getMetadata(self::OUTDATED_BY) !== null => __('client.invoices.upgrade_outdated'),
            $this->getMetadata(self::REPLACED_BY) !== null => __(! $upgrade && Invoice::find($this->getMetadata(self::REPLACED_BY))?->items->contains('type', 'upgrade')
                ? 'client.invoices.replaced_by_upgrade' : 'client.invoices.replaced'),
            default => null,
        };
    }

    /** What the customer reads when this invoice cannot be paid. */
    public function notPayableMessage(): string
    {
        return $this->closingReason() ?? __('client.invoices.invoice_not_payable');
    }

    /** True for an invoice that may disappear: neither issued, nor numbered for good, nor closed. */
    public function isDisposable(): bool
    {
        return ! $this->hasFinalNumber() && ($this->isDraft() || $this->canPay());
    }

    /** The number of an issued invoice never changes, whatever the billing mode has become. */
    private function hasFinalNumber(): bool
    {
        return $this->isElectronicallyLocked()
            || (filled($this->invoice_number) && ! InvoiceSequenceService::isProforma((string) $this->invoice_number));
    }

    /** A gateway fills paymethod, payment_method_id, external_id and fees before the call: they are stored only when its payment settles the invoice. True once this payment settled it, now or before, false when another one did. */
    public function complete(bool $clearBasket = true, bool $allowClosed = false): bool
    {
        $payment = Arr::only($this->getDirty(), ['paymethod', 'payment_method_id', 'external_id', 'fees']);
        if ($this->status !== self::STATUS_PAID && ($allowClosed || $this->canPay()) && $this->settle($payment, $allowClosed)) {
            $this->afterSettlement($clearBasket);

            return true;
        }
        $stored = static::find($this->id);
        // Without the reference of a payment, a paid invoice is only completed again.
        $settled = $stored?->status === self::STATUS_PAID && ($allowClosed || blank($this->external_id) || $stored->wasSettledBy($this->paymethod, $this->external_id));
        if (! $settled && ! $allowClosed) {
            $this->recordUnappliedPayment($this->external_id, $this->total, $this->currency);
        }
        $this->fill(Arr::only($this->getOriginal(), array_keys($payment)));

        return $settled;
    }

    /** Marks the stored invoice as paid, for one caller only: a payment never reopens a closed invoice. */
    private function settle(array $payment, bool $allowClosed = false): bool
    {
        return DB::transaction(function () use ($payment, $allowClosed) {
            $stored = static::whereKey($this->id)->lockForUpdate()->first();
            if ($stored === null) {
                return false;
            }
            $declared = $payment + $stored->only('paymethod', 'external_id');
            $settles = $allowClosed
                ? $stored->status !== self::STATUS_PAID
                : $stored->canPay() && ! $stored->alreadyCounted($declared['paymethod'], $declared['external_id']);
            if (! $settles) {
                return false;
            }
            // Staff who mark an invoice as paid name no payment: the one of a gateway can still come.
            $this->settlement = $stored->storePayment($payment, $allowClosed ? [] : ['gateway' => $declared['paymethod'], 'external_id' => $declared['external_id']]);

            return true;
        }, self::SETTLEMENT_ATTEMPTS);
    }

    /** Only for an invoice that the caller locked and found payable. */
    private function storePayment(array $payment, array $settledBy): InvoiceLog
    {
        $number = $this->hasFinalNumber() ? $this->invoice_number : Invoice::generateInvoiceNumber($this->created_at->format('Y-m'), false);
        static::whereKey($this->id)->update($payment + ['status' => self::STATUS_PAID, 'paid_at' => now(), 'invoice_number' => $number]);

        return InvoiceLog::log($this, InvoiceLog::PAID_INVOICE, $settledBy);
    }

    /** A gateway can name its payment on the invoice that it just settled: its history names it too. */
    public function nameSettlement(): void
    {
        $context = $this->settlement?->context ?? [];
        if (isset($context['gateway']) && blank($context['external_id'] ?? null)) {
            $this->settlement->update(['context' => ['external_id' => $this->external_id] + $context]);
        }
    }

    private function afterSettlement(bool $clearBasket = true): void
    {
        $this->refresh();
        $wasIssued = $this->issued_at !== null;
        $this->items->map(function (InvoiceItem $item) {
            $item->uncancel();
        });

        $this->clearBasket($clearBasket);
        $this->issue();
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceCompleted($this));
    }

    /** Takes the amount from the balance of the customer. The stored invoice decides, locked until the debit and what it pays are written together. */
    public function addBalance(float $amount): bool
    {
        $settled = false;
        $paid = DB::transaction(function () use ($amount, &$settled) {
            $stored = static::whereKey($this->id)->lockForUpdate()->first();
            if (! $stored?->canPay() || ! $stored->canPayWithBalance()) {
                return false;
            }
            // recalculate() already takes the applied balance out of the total, so what is left to pay IS the total.
            $remaining = round((float) $stored->total, 2);
            // invoices.balance keeps 2 decimals: the customer and the invoice move by the same whole cents.
            $amount = min(round($amount, 2), $remaining);
            $settled = $amount >= $remaining;
            if (! $settled && ! $stored->acceptsInstalments()) {
                return false;
            }
            if ($amount < 0.01 || ! $this->customer->tryDeductBalance($amount, self::INSTALMENT_REASON.$this->id)) {
                return false;
            }
            if ($settled) {
                $stored->storePayment(['paymethod' => 'balance'], ['gateway' => 'balance', 'external_id' => $stored->external_id]);
            } else {
                $stored->balance = round((float) $stored->balance + $amount, 2);
                $stored->recalculate();
            }

            return true;
        }, self::SETTLEMENT_ATTEMPTS);
        if ($paid && $settled) {
            $this->afterSettlement();
        } elseif ($paid) {
            $this->refresh();
        }

        return $paid;
    }

    public function refund(bool $clearBasket = true)
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_REFUNDED) {
            return;
        }
        $this->status = self::STATUS_REFUNDED;
        $this->save();

        $this->items->map(function (InvoiceItem $item) {
            $item->refund();
        });
        $this->clearBasket($clearBasket);
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceRefunded($this));
    }

    /** True for good once the customer paid it, even if it was closed since: it is not asked again. */
    public function wasPaid(): bool
    {
        return $this->status === self::STATUS_PAID
            || ($this->paid_at !== null && in_array($this->status, [self::STATUS_CANCELLED, self::STATUS_REFUNDED], true) && $this->paymentDateIsReal());
    }

    /** The import of the v1 dates the payment of every invoice, paid or not, like its creation: then only another trace of the payment counts. */
    private function paymentDateIsReal(): bool
    {
        return $this->paid_at->ne($this->created_at)
            || PaymentTransaction::where('invoice_id', $this->id)->where('type', 'payment')->exists()
            || $this->logs()->where('context->previous_status', self::STATUS_PAID)->exists()
            || $this->creditNotes()->withTrashed()->exists()
            || $this->items()->where(fn ($line) => $line->whereNotNull('delivered_at')->orWhereNotNull('refunded_at'))->exists();
    }

    /** What the team reads when it asks for a state that an invoice paid once does not take. */
    public function paidStaysPaidMessage(string $state): string
    {
        return __($this->status === self::STATUS_PAID ? 'admin.invoices.paid_stays_paid' : 'admin.invoices.closed_after_payment', ['state' => self::getStatuses()[$state]]);
    }

    public function fail(bool $clearBasket = true)
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_FAILED) {
            return;
        }
        $failed = $this->holdingServices(function () {
            // Locked: a payment confirmed at the same time is either seen here or waits for the end of the change.
            if (static::withTrashed()->whereKey($this->id)->lockForUpdate()->first()?->wasPaid()) {
                return false;
            }
            $this->status = self::STATUS_FAILED;
            $this->save();
            // Before a payment that waits for the invoice, which gives its lines back.
            $this->items->each(fn (InvoiceItem $item) => $item->cancel());

            return true;
        });
        if (! $failed) {
            $this->refresh();

            return;
        }

        $this->clearBasket($clearBasket);
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceFailed($this));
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
