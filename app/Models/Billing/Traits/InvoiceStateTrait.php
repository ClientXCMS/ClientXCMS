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
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceSequenceService;
use App\Services\Billing\InvoiceService;
use Illuminate\Support\Facades\DB;

trait InvoiceStateTrait
{
    public function cancel(bool $clearBasket = true)
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_CANCELLED) {
            return;
        }
        $this->status = self::STATUS_CANCELLED;
        $this->save();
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

    /** Closes this invoice while it waits for a payment, leaves a paid one as it is: the stored state decides, as a payment can be confirmed meanwhile. */
    public function cancelUnlessPaid(): void
    {
        DB::transaction(function () {
            $stored = static::whereKey($this->id)->lockForUpdate()->first();
            if ($stored?->isDraft() || $stored?->canPay()) {
                $stored->cancel();
            }
        });
        $this->refresh();
    }

    /**
     * Closes this unpaid invoice, as the period of the service it bills was paid on another one. The balance already used on it goes back to the customer.
     * It stays open when it bills anything else, or when a part of it was paid another way.
     */
    public function closeForPeriodPaidOn(Invoice $paid, Service $service): void
    {
        $instalment = (float) $this->balance;
        if ($this->billsMoreThan($service) || ($instalment > 0 && ($this->customer === null || round($this->paidFromBalance() - $instalment, 2) < 0))) {
            return;
        }
        if ($instalment > 0) {
            $this->customer->addFund($instalment, __('client.invoices.balance.returned', ['number' => $this->identifier()]));
            $this->balance = 0;
            // The amounts of an issued invoice are final.
            $this->isElectronicallyLocked() ? $this->save() : $this->recalculate();
        }
        $this->attachMetadata(self::PERIOD_PAID_ON, $paid->id);
        $this->cancel();
    }

    private function billsMoreThan(Service $service): bool
    {
        return $this->items->whereNull('parent_id')->contains(fn (InvoiceItem $item) => match ($item->type) {
            'renewal' => $item->related_id !== $service->id,
            'upgrade' => $service->upgrades()->whereKey($item->related_id)->doesntExist(),
            default => true,
        });
    }

    /** What the customer paid on this invoice with the balance, as their history tells it: staff or a quote can also set the balance of an invoice. */
    private function paidFromBalance(): float
    {
        return (float) ActionLog::where('action', ActionLog::BALANCE_CHANGED)
            ->where('model', Customer::class)->where('model_id', (string) $this->customer_id)
            ->where('payload->reason', 'like', '% '.self::INSTALMENT_REASON.$this->id)
            ->with('entries')->get()->flatMap->entries->where('attribute', 'balance')
            ->sum(fn ($entry) => (float) $entry->old_value - (float) $entry->new_value);
    }

    public function isClosedForPeriodPaidElsewhere(): bool
    {
        return $this->status === self::STATUS_CANCELLED && $this->getMetadata(self::PERIOD_PAID_ON) !== null;
    }

    /** What the customer reads when this invoice cannot be paid. */
    public function notPayableMessage(): string
    {
        if (! $this->isClosedForPeriodPaidElsewhere()) {
            return __('client.invoices.invoice_not_payable');
        }

        return __($this->items->contains('type', 'upgrade') ? 'client.invoices.period_already_paid_upgrade' : 'client.invoices.period_already_paid');
    }

    /** True for an invoice that may disappear: neither issued, nor numbered for good, nor closed. */
    public function isDisposable(): bool
    {
        return ! $this->isElectronicallyLocked()
            && ($this->isDraft() || $this->canPay())
            && (blank($this->invoice_number) || InvoiceSequenceService::isProforma((string) $this->invoice_number));
    }

    public function complete(bool $clearBasket = true, bool $allowClosed = false)
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_PAID) {
            return;
        }
        if (! $allowClosed && ! $this->canPay()) {
            $this->logIgnoredPayment();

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
        $affected = $query->update([
            'status' => self::STATUS_PAID,
            'paid_at' => $paidAt,
            'invoice_number' => $newInvoiceNumber,
        ]);
        if ($affected === 0) {
            if (! $allowClosed && static::whereKey($this->id)->value('status') !== self::STATUS_PAID) {
                $this->logIgnoredPayment();
            }

            return;
        }
        $this->refresh();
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

    private function logIgnoredPayment(): void
    {
        logger()->warning('Payment ignored on a closed invoice', ['invoice_id' => $this->id]);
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
