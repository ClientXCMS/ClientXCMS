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
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Support\Collection;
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

    /** Returns true when this call marked the invoice as paid. */
    public function complete(bool $clearBasket = true, bool $allowClosed = false): bool
    {
        $wasIssued = $this->issued_at !== null;
        if ($this->status === self::STATUS_PAID) {
            return false;
        }
        if (! $allowClosed && ! $this->canPay()) {
            $this->logIgnoredPayment();

            return false;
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

            return false;
        }
        $this->refresh();
        ActionLog::log(ActionLog::INVOICE_PAID, self::class, $this->id, auth('admin')->id(), auth('web')->id());
        $this->items->map(function (InvoiceItem $item) {
            $item->uncancel();
        });

        $this->clearBasket($clearBasket);
        $this->issue();
        if (! $wasIssued) {
            $this->generatePdf(true);
        }
        event(new InvoiceCompleted($this));

        return true;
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
            $instalment = round((float) $invoice->balance, 2);
            if ($instalment > 0 && $invoice->canPayWithBalance()) {
                $invoice->balance = 0;
                if (! $invoice->isElectronicallyLocked()) {
                    $invoice->total = round((float) $invoice->total + $instalment, 2);
                }
                $invoice->save();
                $invoice->customer?->addFund($instalment, 'Cancelled invoice #'.$invoice->id);
            }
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

    private function logIgnoredPayment(): void
    {
        $context = ['gateway' => $this->paymethod, 'external_id' => $this->external_id];
        logger()->warning('Payment ignored on a closed invoice', ['invoice_id' => $this->id] + $context);
        if (in_array(static::whereKey($this->id)->value('status'), [self::STATUS_PAID, self::STATUS_REFUNDED], true)) {
            return;
        }
        // Money was taken for an invoice that is cancelled or out of date: staff find it in its history, once per payment.
        $known = InvoiceLog::where('invoice_id', $this->id)->where('status', InvoiceLog::PAYMENT_IGNORED)->get()
            ->contains(fn (InvoiceLog $log) => ($log->context['external_id'] ?? null) === $this->external_id);
        if (! $known) {
            InvoiceLog::log($this, InvoiceLog::PAYMENT_IGNORED, $context);
        }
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
