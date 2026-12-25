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
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceService;
use Illuminate\Support\Facades\DB;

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
            if (! $this->canPay() || $amount <= 0 || $amount >= $this->amountDue() || $this->hasPartialPayment($reference)) {
                return false;
            }
            $this->addInstalment($amount);
            InvoiceLog::log($this, InvoiceLog::PARTIAL_PAYMENT, ['gateway' => $gateway, 'external_id' => $reference, 'amount' => number_format($amount, 2, '.', '').' '.$this->currency]);

            return true;
        });
    }

    public function hasPartialPayment(string $reference): bool
    {
        return InvoiceLog::where('invoice_id', $this->id)->where('status', InvoiceLog::PARTIAL_PAYMENT)->get()->pluck('context.external_id')->contains($reference);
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
