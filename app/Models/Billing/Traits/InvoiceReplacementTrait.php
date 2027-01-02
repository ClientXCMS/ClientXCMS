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
use App\Models\Billing\CustomItem;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\SavedPaymentService;
use App\Services\Billing\ServiceWithdrawal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** An unpaid invoice whose period or upgrade is billed by another one: how it closes, and the links its customer and staff follow from one to the other. */
trait InvoiceReplacementTrait
{
    /** Closes this unpaid invoice, as the period of the service it bills was paid on another one. */
    public function closeForPeriodPaidOn(Invoice $paid, Service $service): void
    {
        if ($this->stopBilling($service)) {
            $this->linkTo($paid, self::PERIOD_PAID_ON);
        }
    }

    /** Stops billing this service here: this unpaid invoice closes, and what else it bills is due on a new one. False when it stays as it is: it is paid, a payment was taken for it, or a part of it was paid another way. */
    public function stopBilling(Service $service, bool $evenOnceTaken = false, bool $evenOnPage = false): bool
    {
        return $this->holdingServices(function () use ($service, $evenOnceTaken, $evenOnPage) {
            $this->refreshLocked();
            if (! $this->canPay() || $this->isSettledAnotherWay() || (! $evenOnceTaken && ($this->hasPaymentTaken(held: true) || SavedPaymentService::waitsForAnswer($this)))) {
                return false;
            }
            if ($this->billsMoreThan($service)) {
                return app(ServiceWithdrawal::class)->withdraw($this, $service, $evenOnPage);
            }
            $this->cancel();

            return $this->status === self::STATUS_CANCELLED;
        });
    }

    /** The locked row, not the snapshot of the transaction, tells whether a payment was confirmed meanwhile. */
    public function refreshLocked(): void
    {
        $stored = static::whereKey($this->id)->lockForUpdate()->firstOrFail();
        $this->setRawAttributes($stored->getAttributes(), true)->unsetRelation('items');
    }

    /** Nothing bills this service any more: closes this invoice while it waits for a payment, or takes only this service off it when it bills others. One that must not change stays due for these, and upToDate() takes the service off it later. */
    public function cancelUnlessPaidFor(Service $service): void
    {
        if ($this->cancelsWith($service)) {
            $this->cancelUnlessPaid();
        } elseif (! $this->stopBilling($service)) {
            Service::withTrashed()->whereKey($service->id)->where('invoice_id', $this->id)->update(['invoice_id' => null]);
        }
        // Meanwhile, the withdrawal of another service can have moved this one to the invoice that bills the rest.
        static::whereKeyNot($this->id)->find(Service::withTrashed()->whereKey($service->id)->value('invoice_id'))?->cancelUnlessPaidFor($service);
    }

    /** The invoice to pay: this one, or the one that bills what is still due when a line of this one is outdated. A page left open holds this back, unless another payment starts now. */
    public function upToDate(bool $payingNow = false): Invoice
    {
        $invoice = $this;
        while ($invoice->canPay() && ($payingNow || ! $invoice->isBeingPaid()) && ($service = $invoice->outdatedService()) !== null && $invoice->stopBilling($service, evenOnPage: true)) {
            $invoice = $invoice->linkedInvoices(self::REPLACED_BY)->last() ?? $invoice;
        }

        return $invoice;
    }

    private function outdatedService(): ?Service
    {
        $line = $this->items->first(fn (InvoiceItem $item) => $item->isOutdated());

        return $line === null ? null : Service::withTrashed()->find($line->type === 'renewal' ? $line->related_id : Upgrade::whereKey($line->related_id)->value('service_id'));
    }

    /** To call before any payment of the customer starts. What to tell them when it is refused, null when it can go on. */
    public function refusePayment(): ?string
    {
        $due = $this->upToDate(payingNow: true);
        if (! $this->canPay()) {
            return $this->notPayableMessage();
        }
        if (($taken = $this->paymentTakenMessage()) !== null) {
            return $taken;
        }

        return match (true) {
            $due->outdatedService() === null => null,
            SavedPaymentService::waitsForAnswer($due) => __('store.checkout.payment_in_progress'),
            default => __('client.invoices.outdated'),
        };
    }

    /** False when it waits for the payment of something else than this service too. */
    public function cancelsWith(Service $service): bool
    {
        return ! $this->canPay() || ! $this->billsMoreThan($service);
    }

    /** Closes this unpaid invoice, as a newer one takes its place. It stays open while it is being paid: that payment would be lost. */
    public function closeReplacedBy(Invoice $invoice, Service $service): void
    {
        if ($this->canBeReplaced() && $this->stopBilling($service)) {
            $this->markReplacedBy($invoice);
        }
    }

    /** False while it is being paid, or when a part of it was paid another way than from the balance. */
    public function canBeReplaced(): bool
    {
        return ! $this->isBeingPaid() && ! $this->isSettledAnotherWay();
    }

    private function isSettledAnotherWay(): bool
    {
        return $this->instalmentToReturn() < (float) $this->balance;
    }

    public function markReplacedBy(Invoice $invoice): void
    {
        $this->linkTo($invoice, self::REPLACED_BY);
    }

    /** Closes this order, as a newer one of the same basket takes its place: that basket stays as it is. */
    public function closeOrderReplacedBy(Invoice $order): void
    {
        $this->cancel(false);
        $this->markReplacedBy($order);
    }

    /** Once the payment of an order is taken, those the same basket gave before it are no longer due, nor the next ones that bill a part of it again. Those whose payment was taken too stay open. Never throws, so that a delivery goes on. */
    public function closeOtherOrders(): void
    {
        if ($this->getMetadata('basket') === null) {
            return;
        }
        try {
            DB::transaction(function () {
                // An order holds its basket until it is stored: the one made at the same time is read too.
                Basket::whereKey($this->getMetadata('basket'))->lockForUpdate()->first();
                $ids = static::where('customer_id', $this->customer_id)->whereKeyNot($this->id)
                    ->whereHas('metadata', fn ($metadata) => $metadata->where('key', 'basket')->where('value', $this->getMetadata('basket')))->pluck('id');
                static::whereKey($ids)->orderBy('id')->lockForUpdate()->get()
                    ->filter(fn (Invoice $other) => $other->canPay() && ! $other->isSettledAnotherWay() && ! $other->hasPaymentTaken(held: true)
                        && ($other->id < $this->id || $this->bills($other->basketRows())))
                    ->each->closeOrderReplacedBy($this);
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Once this closed invoice is paid after all, those that took its place are no longer due when they bill nothing else. Never throws, so that a delivery goes on. */
    public function closePaidReplacements(): void
    {
        rescue(function () {
            for ($seen = [$this->id], $next = $this->linkedInvoices(self::REPLACED_BY); ($invoice = $next->whereNotIn('id', $seen)->first()) !== null; $seen[] = $invoice->id) {
                $invoice->closeForLinesPaidOn($this);
                $next = $next->merge($invoice->linkedInvoices(self::REPLACED_BY));
            }
        });
    }

    private function closeForLinesPaidOn(Invoice $paid): void
    {
        $this->holdingServices(function () use ($paid) {
            $this->refreshLocked();
            $others = $this->countedLines()->filter(fn (int $count, string $line) => $count > ($paid->countedLines()[$line] ?? 0));
            if ($this->canPay() && ! $this->isSettledAnotherWay() && ! $this->hasPaymentTaken(held: true) && $others->isEmpty()) {
                $this->cancel();
                $this->linkTo($paid, self::PERIOD_PAID_ON);
            }
        });
    }

    /** @return Collection<string, int> how many times each line is billed here; a custom item is copied with its line */
    private function countedLines(): Collection
    {
        return $this->items->toBase()->countBy(fn (InvoiceItem $line) => implode('|', [$line->type, $line->type === CustomItem::CUSTOM_ITEM ? '' : $line->related_id, $line->name, $line->quantity, (float) $line->unit_price_ht, (float) $line->unit_setup_ht]));
    }

    /** Keeps what this invoice was made from: the basket, its rows and what it showed. */
    public function rememberBasket(Basket $basket): void
    {
        $this->attachMetadata('basket', $basket->id);
        $this->attachMetadata('basket_rows', $basket->rows->pluck('id')->implode(','));
        $this->attachMetadata('basket_fingerprint', $basket->fingerprint());
    }

    /** @return array<int, string> the rows of the basket that this order bills */
    private function basketRows(): array
    {
        return array_filter(explode(',', (string) $this->getMetadata('basket_rows')));
    }

    /** True when this order was made from one of these rows of its basket. */
    private function bills(array $rows): bool
    {
        return array_intersect($this->basketRows(), $rows) !== [];
    }

    /** True while the payment of an order that bills a part of this basket was taken: nothing else orders them meanwhile. */
    public static function isPaymentTakenFor(Basket $basket): bool
    {
        $rows = $basket->rows->modelKeys();

        return static::where('customer_id', $basket->user_id)->whereIn('status', [self::STATUS_PENDING, self::STATUS_FAILED])
            ->whereHas('metadata', fn ($metadata) => $metadata->where('key', 'basket')->where('value', (string) $basket->id))->get()
            ->contains(fn (Invoice $order) => ($order->basketRows() === [] || $order->bills($rows)) && $order->hasPaymentTaken());
    }

    /** False for an invoice made before its basket was kept with it. */
    public function isMadeFrom(Basket $basket): bool
    {
        return $this->getMetadata('basket_fingerprint') === $basket->fingerprint();
    }

    /** Closes this unpaid upgrade, as another one changed the product its price was worked out from. A payment already taken would give the former product back: staff are told of it once it is confirmed. */
    public function closeOutdatedBy(Upgrade $upgrade, Service $service): void
    {
        if ($this->stopBilling($service, evenOnceTaken: true)) {
            $this->attachMetadata(self::OUTDATED_BY, $upgrade->id);
            if ($upgrade->invoice !== null) {
                $this->markReplacedBy($upgrade->invoice);
            }
        }
    }

    /** Closes this unpaid upgrade, as the service was renewed since: its price was worked out for the former period. Staff are told of a payment already taken once it is confirmed. */
    public function closeRenewedOn(Invoice $paid, Service $service): void
    {
        if ($this->stopBilling($service, evenOnceTaken: true)) {
            $this->addLink(self::RENEWED_ON, $paid);
        }
    }

    /** True while a payment asked for can still settle this invoice: its page is open or a saved payment has no answer, for 24 hours at most as at Stripe, a provider has yet to confirm the one it took, or staff check it. The balance answers at once. */
    public function isBeingPaid(): bool
    {
        return $this->openPages() !== [] || SavedPaymentService::waitsForAnswer($this) || $this->hasPaymentTaken();
    }

    /** True once a payment was taken for this invoice and did not settle it: its provider has yet to confirm it, or staff check it. A caller that holds this invoice reads the payments stored until now, not the snapshot of its transaction. */
    public function hasPaymentTaken(bool $held = false): bool
    {
        return SavedPaymentService::isAwaited($this, held: $held) || SavedPaymentService::waitsForStaff($this, $held);
    }

    /** For extensions: true while a provider has yet to confirm the payment that it took, as in 2.18. */
    public function hasPaymentInProgress(): bool
    {
        return SavedPaymentService::isAwaited($this);
    }

    /** What the customer reads while a payment taken for this invoice waits for its provider or for staff. */
    public function paymentTakenMessage(): ?string
    {
        return match (true) {
            SavedPaymentService::waitsForStaff($this) => __('store.checkout.payment_to_check'),
            $this->hasPaymentInProgress() => __('store.checkout.payment_in_progress'),
            default => null,
        };
    }

    /** @return array<int, string> the gateways whose page is open: a customer can open several, and the last line of each one tells */
    private function openPages(): array
    {
        return $this->logs()->whereIn('status', [InvoiceLog::PAY_INVOICE, InvoiceLog::FAILED_INVOICE, InvoiceLog::PAYMENT_LEFT])->orderBy('id')->get()->toBase()
            ->keyBy(fn (InvoiceLog $log) => $log->context['gateway'] ?? '')->except([BalanceType::UUID, NoneGatewayType::UUID])
            ->filter(fn (InvoiceLog $log) => $log->status === InvoiceLog::PAY_INVOICE && $log->created_at->isAfter(now()->subHours(24)))->keys()->all();
    }

    /** The provider ended this payment without taking it: the invoice waits for another one. */
    public function endPayment(string $status, string $gateway, ?string $payment): void
    {
        if ($this->canPay() && ($payment !== null && SavedPaymentService::isAwaited($this, $payment) || in_array($gateway, $this->openPages(), true))) {
            InvoiceLog::log($this, $status, ['gateway' => $gateway, 'external_id' => $payment]);
        }
    }

    private function billsMoreThan(Service $service): bool
    {
        return $this->items->whereNull('parent_id')->contains(fn (InvoiceItem $item) => match ($item->type) {
            'renewal' => $item->related_id !== $service->id,
            'upgrade' => $service->upgrades()->whereKey($item->related_id)->doesntExist(),
            default => true,
        });
    }

    /** Why another invoice or an upgrade closed this one, null when nothing did. */
    public function closingReason(): ?string
    {
        $upgrade = $this->items->contains('type', 'upgrade');

        return match (true) {
            $this->status !== self::STATUS_CANCELLED => null,
            $this->getMetadata(self::PERIOD_PAID_ON) !== null => __($upgrade ? 'client.invoices.period_already_paid_upgrade' : 'client.invoices.period_already_paid'),
            $this->getMetadata(self::OUTDATED_BY) !== null => __('client.invoices.upgrade_outdated'),
            $this->getMetadata(self::RENEWED_ON) !== null => __('client.invoices.upgrade_before_renewal'),
            $this->getMetadata(self::REPLACED_BY) !== null => __(! $upgrade && $this->linkedInvoices(self::REPLACED_BY)->last()?->items->contains('type', 'upgrade')
                ? 'client.invoices.replaced_by_upgrade' : 'client.invoices.replaced'),
            default => null,
        };
    }

    /** @deprecated since 2.17.4, closingReason() tells every reason. */
    public function isClosedForPeriodPaidElsewhere(): bool
    {
        return $this->status === self::STATUS_CANCELLED && $this->getMetadata(self::PERIOD_PAID_ON) !== null;
    }

    /** What the customer reads when this invoice cannot be paid. */
    public function notPayableMessage(): string
    {
        return $this->closingReason() ?? __('client.invoices.invoice_not_payable');
    }

    /**
     * The invoices that this one replaces or that replace it, as text or with a link to each when a route is given.
     *
     * @return array<string, string> by kind of link
     */
    public function linkNotices(?string $route = null): array
    {
        return collect(self::LINKS)->mapWithKeys(fn (string $link) => [$link => $this->linkedInvoices($link)])->filter->isNotEmpty()
            ->map(fn (Collection $invoices, string $link) => __('client.invoices.links.'.$link, ['invoices' => $invoices->map(function (Invoice $invoice) use ($route) {
                $name = __('client.invoices.links.invoice', ['number' => $invoice->identifier()]);

                return $route === null ? $name : '<a href="'.route($route, $invoice, false).'">'.e($name).'</a>';
            })->implode(', ')]))->all();
    }

    /** Shows these links on the page of this invoice, with the reason of its closing for its customer. */
    public function flashLinkNotices(string $route, ?string $reason = null): void
    {
        $kind = $this->status === self::STATUS_CANCELLED ? 'warning' : 'info';
        $notices = collect([session($kind), $reason, ...array_values($this->linkNotices($route))])->filter();
        if ($notices->isNotEmpty()) {
            session()->now($kind, $notices->implode('<br>'));
        }
    }

    private function linkTo(Invoice $other, string $link): void
    {
        $this->addLink($link, $other);
        $other->addLink(self::REPLACES, $this);
    }

    private function addLink(string $link, Invoice $other): void
    {
        $ids = array_filter(explode(',', (string) $this->metadata()->where('key', $link)->value('value')));
        if (in_array((string) $other->id, $ids, true)) {
            return;
        }
        $this->attachMetadata($link, implode(',', [...$ids, $other->id]));
        InvoiceLog::log($this, $link, ['invoice' => $other->identifier()]);
    }

    /** @return Collection<int, Invoice> the invoices of the same customer, in the order they were linked */
    private function linkedInvoices(string $link): Collection
    {
        $ids = $this->exists ? $this->getMetadata($link) : null;
        if ($ids === null) {
            return new Collection;
        }
        $ids = explode(',', $ids);

        return Invoice::whereKey($ids)->where('customer_id', $this->customer_id)->where('status', '!=', self::STATUS_DRAFT)->get()
            ->sortBy(fn (Invoice $invoice) => array_search((string) $invoice->id, $ids, true))->values();
    }
}
