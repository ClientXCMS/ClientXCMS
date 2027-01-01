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

namespace App\Services\Provisioning;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\DTO\Store\UpgradeDTO;
use App\Exceptions\ExternalApiException;
use App\Exceptions\WrongPaymentException;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Store\RecurringService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ServiceService
{
    public static function changeServiceStatus(Request $request, Service $service, string $status): array
    {
        if ($status == 'unsuspend') {
            $result = $service->unsuspend();
        } elseif ($status == 'suspend' && $service->isPending()) {
            $result = new ServiceStateChangeDTO($service, false, __('provisioning.admin.services.suspend.pending', ['id' => $service->id]));
        } elseif ($status == 'suspend') {
            $result = $service->suspend(! empty($request->get('reason')) ? $request->get('reason') : 'No reason provided', $request->has('notify'));
        } elseif ($status == 'expire') {
            $result = $service->expire(true);
            $status = 'terminate';
        } elseif ($status == 'cancel_delivery') {
            $invoice = $service->serviceRenewals->first()?->invoice;
            $invoice?->cancelUnlessPaidFor($service);
            // A paid invoice stays open for delivery: its line is closed, or the next scheduled run delivers the service.
            $service->pendingInvoiceItems()->get()->each->cancel();
            $result = $service->cancel('Cancelled by delivery', new \DateTime, true);
            $result->data['paid_invoice'] = $invoice?->status === Invoice::STATUS_PAID ? $invoice->invoice_number : null;
            $status = 'cancel';
        } elseif ($status == 'cancel') {
            if ($service->cancelled_at != null) {
                $result = $service->uncancel();
                $status = 'uncancel';
            } else {
                $reason = CancellationReason::find($request->get('reason'))->reason ?? 'No reason provided';
                $date = $request->expiration == 'end_of_period' ? $service->expires_at : new \DateTime;
                $result = $service->cancel($reason, $date, $request->get('expiration') == 'now');
            }
        } else {
            $result = new ServiceStateChangeDTO($service, false, 'Invalid status');
        }

        return [
            $result, $status,
        ];
    }

    /**
     * @param  Service  $service  - service to create invoice for
     * @param  string  $billing  - billing type
     * @param  string  $mode  - InvoiceService::CREATE_INVOICE or InvoiceService::APPEND_SERVICE
     * @param  int|null  $invoice_id  - append to existing invoice
     * @param  Collection<int, Invoice>|null  $closed  - invoices already closed, that this one replaces
     *
     * @throws \WrongPaymentException
     */
    public static function createRenewalInvoice(Service $service, string $billing, string $mode = InvoiceService::CREATE_INVOICE, ?int $invoice_id = null, ?Collection $closed = null): Invoice
    {
        if ($service->billing == 'onetime') {
            throw new WrongPaymentException('Cannot create invoice for onetime billing');
        }

        if ($service->isIncludedInPack()) {
            throw new WrongPaymentException(__('provisioning.admin.services.renewals.included_in_pack'));
        }

        if (! in_array($mode, [InvoiceService::CREATE_INVOICE, InvoiceService::APPEND_SERVICE], true)) {
            throw new WrongPaymentException('Invalid mode for invoice creation');
        }

        return DB::transaction(function () use ($service, $billing, $mode, $invoice_id, $closed) {
            $exists = Service::query()->whereKey($service->id)->lockForUpdate()->exists();
            if (! $exists) {
                throw new WrongPaymentException('Service not found while locking for renewal');
            }
            $closed = ($closed ?? new Collection)->merge($mode === InvoiceService::CREATE_INVOICE ? self::cancelUpgradesWithRenewal($service) : []);
            $service->refresh();
            if ($service->type === \App\Contracts\Store\ProductTypeInterface::DOMAIN && ! $service->hasBilling($billing)) {
                throw new WrongPaymentException('Domain renewal period is not configured for this TLD and currency');
            }

            $existingInvoice = self::findReusablePendingInvoice($service, $billing);
            if ($existingInvoice !== null) {
                if ($service->invoice_id !== $existingInvoice->id) {
                    $service->update(['invoice_id' => $existingInvoice->id]);
                }
                $closed->each->markReplacedBy($existingInvoice);

                return $existingInvoice;
            }

            // Either nothing pending, or pending but with a different billing
            // cycle. In the latter case findReusablePendingInvoice returned
            // null and we still must clean up.
            $closed = $closed->merge(self::cancelStalePendingRenewals($service, $billing));

            if ($mode === InvoiceService::CREATE_INVOICE) {
                return InvoiceService::createInvoiceFromService($service, $billing, function (Invoice $invoice) use ($service, $closed) {
                    $service->update(['invoice_id' => $invoice->id]);
                    $closed->each->markReplacedBy($invoice);
                    self::closeInvoicesReplacedBy($service, $invoice);
                });
            }

            // APPEND_SERVICE
            $invoice = Invoice::where('customer_id', $service->customer_id)
                ->whereIn('status', [Invoice::STATUS_PENDING, Invoice::STATUS_DRAFT])->find($invoice_id);
            if ($invoice === null) {
                throw new WrongPaymentException('Invoice not found');
            }
            InvoiceService::appendServiceOnExistingInvoice($service, $invoice, $billing);
            $closed->each->markReplacedBy($invoice);
            self::closeInvoicesReplacedBy($service, $invoice);

            return $invoice;
        }, Invoice::SETTLEMENT_ATTEMPTS);
    }

    /**
     * The invoices a customer can still pay for an upgrade of this service that also bill its next period.
     *
     * @return Collection<int, Invoice>
     */
    private static function unpaidUpgradesWithRenewal(Service $service): Collection
    {
        return Invoice::whereIn('id', $service->upgrades()->select('invoice_id'))
            ->whereIn('status', [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])
            ->whereHas('items', fn ($line) => $line->where('type', 'renewal')->where('related_id', $service->id))
            ->latest('id')->get();
    }

    /** The invoice of the next period of this service while staff have to check a payment received for it: until then, nothing else bills that period. */
    public static function renewalWaitingForStaff(Service $service): ?Invoice
    {
        $linked = $service->invoice;
        // A paid one is not waited for: its period is billed.
        $bills = $linked?->canPay()
            || ($linked?->status !== Invoice::STATUS_PAID && $linked?->items()->where('type', 'renewal')->where('related_id', $service->id)->whereNull('delivered_at')->exists());

        return self::unpaidUpgradesWithRenewal($service)->prepend($bills ? $linked : null)->filter()
            ->first(fn (Invoice $invoice) => SavedPaymentService::waitsForStaff($invoice));
    }

    /** The invoice of the next period of this service while a payment was taken for it, one that staff check first: whatever the cycle asked for, nothing else bills that period until its provider or staff answer. */
    public static function renewalWithPaymentTaken(Service $service): ?Invoice
    {
        return self::renewalWaitingForStaff($service)
            ?? self::unpaidInvoices($service, null, fn ($line) => $line->where('type', 'renewal')->where('related_id', $service->id))->first->hasPaymentTaken();
    }

    /**
     * A period is payable on one invoice only: its renewal takes the place of the unpaid upgrades that bill it too, unless they are being paid.
     *
     * @return Collection<int, Invoice>
     */
    public static function cancelUpgradesWithRenewal(Service $service): Collection
    {
        return DB::transaction(function () use ($service) {
            // Same lock order as the creation of a renewal.
            Service::query()->whereKey($service->id)->lockForUpdate()->first();

            return self::unpaidUpgradesWithRenewal($service)->filter(fn (Invoice $invoice) => ! $invoice->isBeingPaid() && $invoice->stopBilling($service))->values();
        });
    }

    /**
     * The next period of a service, like its next product, is payable on one invoice: this new one takes the place of those still to pay for them.
     * A renewal stays open when it is being paid, or when an upgrade would replace it while the customer could not ask for it again.
     */
    public static function closeInvoicesReplacedBy(Service $service, Invoice $invoice): void
    {
        if (! $invoice->canPay()) {
            return;
        }
        DB::transaction(function () use ($service, $invoice) {
            $service = Service::query()->whereKey($service->id)->lockForUpdate()->first();
            if ($service === null) {
                return;
            }
            $lines = $invoice->items()->whereNull('delivered_at')->get();
            $upgrades = $lines->where('type', 'upgrade')->isNotEmpty();
            $renews = $lines->where('type', 'renewal')->where('related_id', $service->id)->isNotEmpty();
            $linked = $service->invoice_id;
            $replaced = $upgrades ? self::unpaidUpgrades($service, $invoice->id) : new Collection;
            if ($renews && (! $upgrades || $service->canRenew())) {
                $replaced = $replaced->merge(self::unpaidInvoices($service, $invoice->id, fn ($line) => $line->where('type', 'renewal')->where('related_id', $service->id)));
            }
            $replaced->each(fn (Invoice $previous) => $previous->closeReplacedBy($invoice, $service));
            if ($renews && $linked !== null && $service->refresh()->invoice_id === null) {
                $service->update(['invoice_id' => $invoice->id]);
            }
        });
    }

    /** An upgrade was just paid or delivered: the prices of the others started from the previous product. Never throws, so that a delivery goes on. */
    public static function closeUpgradesOutdatedBy(Upgrade $upgrade): void
    {
        try {
            DB::transaction(function () use ($upgrade) {
                $service = Service::query()->whereKey($upgrade->service_id)->lockForUpdate()->first();
                if ($service !== null) {
                    self::unpaidUpgrades($service, $upgrade->invoice_id)->each(fn (Invoice $invoice) => $invoice->closeOutdatedBy($upgrade, $service));
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The cycle of the next period an upgrade bills too, null when it bills none: the one still to pay, which it replaces, or the one of a service about to end.
     * A period whose payment was already taken on its own invoice is not billed twice.
     */
    public static function cycleBilledWithUpgrade(Service $service, Product $product): ?string
    {
        $renewal = fn ($line) => $line->where('type', 'renewal')->where('related_id', $service->id);
        $unpaid = $service->canRenew() ? self::unpaidInvoices($service, null, $renewal) : new Collection;
        if ($unpaid->contains->hasPaymentTaken()) {
            return null;
        }
        if ($unpaid->isNotEmpty() && $unpaid->every->canBeReplaced()) {
            $cycle = self::billedCycle($unpaid->last()->items()->where($renewal)->latest('id')->first(), $service);
            $price = $product->getPriceByCurrency($service->currency, $cycle);
            if ($price->recurring === $cycle && $price->currency === $service->currency) {
                return $cycle;
            }
        }

        return UpgradeDTO::mustForceRenewal($service) ? $service->billing : null;
    }

    /** An upgrade was delivered: the next period, when it waits for a payment, is due at the price of the new product. Never throws, so that a delivery goes on. */
    public static function billRenewalAgainAfter(Upgrade $upgrade): void
    {
        try {
            DB::transaction(function () use ($upgrade) {
                $service = Service::query()->whereKey($upgrade->service_id)->lockForUpdate()->first();
                $renewal = fn ($line) => $line->where('type', 'renewal')->where('related_id', $service?->id);
                // Paid with the upgrade, the next period closes the other invoices that bill it once it is delivered.
                if (! $service?->canRenew() || $upgrade->invoice?->items()->where($renewal)->exists()) {
                    return;
                }
                $billing = $service->billing;
                $closed = self::unpaidInvoices($service, $upgrade->invoice_id, $renewal)
                    ->filter(function (Invoice $invoice) use ($service, $renewal, &$billing) {
                        $line = $invoice->items()->where($renewal)->latest('id')->first();
                        $billing = self::billedCycle($line, $service);

                        return ! $invoice->isBeingPaid() && InvoiceService::isRenewalPriceOutdated($service, $line) && $invoice->stopBilling($service);
                    });
                if ($closed->isNotEmpty()) {
                    self::createRenewalInvoice($service, $billing, closed: $closed);
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function hasUpgradeWithPaymentTaken(Service $service): bool
    {
        return self::unpaidUpgrades($service, null)->contains->hasPaymentTaken();
    }

    /** @return Collection<int, Invoice> */
    private static function unpaidUpgrades(Service $service, ?int $except): Collection
    {
        return self::unpaidInvoices($service, $except, fn ($line) => $line->where('type', 'upgrade')->whereIn('related_id', $service->upgrades()->where('upgraded', false)->select('id')));
    }

    /**
     * The invoices of a customer still to pay that have such a line, locked. One that is delivered already stays due.
     *
     * @return Collection<int, Invoice>
     */
    private static function unpaidInvoices(Service $service, ?int $except, \Closure $line): Collection
    {
        $unpaid = [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED];
        $ids = Invoice::where('customer_id', $service->customer_id)->whereIn('status', $unpaid)->when($except, fn ($invoice) => $invoice->whereKeyNot($except))
            ->whereHas('items', $line)->whereDoesntHave('items', fn ($item) => $item->whereNotNull('delivered_at'))->pluck('id');

        return Invoice::whereKey($ids)->whereIn('status', $unpaid)->orderBy('id')->lockForUpdate()->get();
    }

    /** The next period of a service has just been paid: the other invoices that bill it are closed, those already delivered stay due. Never throws, so that a delivery goes on. */
    public static function closeInvoicesOfPaidPeriod(Service $service, Invoice $paid): void
    {
        try {
            DB::transaction(function () use ($service, $paid) {
                // Same lock order as the creation of a renewal.
                Service::query()->whereKey($service->id)->lockForUpdate()->first();
                $ids = Invoice::where('customer_id', $paid->customer_id)->whereKeyNot($paid->id)
                    ->whereHas('items', fn ($line) => $line->where('type', 'renewal')->where('related_id', $service->id)->whereNull('delivered_at'))->pluck('id');
                Invoice::whereKey($ids)->whereIn('status', [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])->lockForUpdate()->get()
                    ->each(fn (Invoice $invoice) => $invoice->closeForPeriodPaidOn($paid, $service));
                // The price of an upgrade counts the days left before this payment.
                self::unpaidUpgrades($service, $paid->id)->each(fn (Invoice $invoice) => $invoice->closeRenewedOn($paid, $service));
            }, Invoice::SETTLEMENT_ATTEMPTS);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The scheduled renewal of a service: the upgrade its customer asked for already bills the next period, so no other invoice is added. */
    public static function createScheduledRenewalInvoice(Service $service): Invoice
    {
        return DB::transaction(function () use ($service) {
            // The customer can ask for the upgrade while the task runs: it is looked for once their request is over.
            Service::query()->whereKey($service->id)->lockForUpdate()->first();
            $service->refresh();
            $upgrade = self::unpaidUpgradesWithRenewal($service)
                ->filter(fn (Invoice $invoice) => $invoice->status === Invoice::STATUS_PENDING || SavedPaymentService::waitsForStaff($invoice))
                ->first(fn (Invoice $invoice) => self::billedCycle($invoice->items->where('related_id', $service->id)->firstWhere('type', 'renewal'), $service) === $service->billing);

            return $upgrade ?? self::createRenewalInvoice($service, $service->billing);
        });
    }

    /**
     * Locate an open pending invoice we can safely reuse for the requested
     * billing cycle, or the one whose payment was taken, whatever its cycle. Returns null if there is nothing pending, or if the
     * pending invoice targets a different billing cycle (caller is expected
     * to cancel it before issuing a new one).
     */
    private static function findReusablePendingInvoice(Service $service, string $requestedBilling): ?Invoice
    {
        $taken = self::renewalWithPaymentTaken($service)?->refresh();
        if ($taken?->canPay()) {
            return $taken;
        }
        $renewal = ServiceRenewals::query()
            ->where('service_id', $service->id)
            ->where('status', ServiceRenewals::STATUS_PENDING)
            ->whereNull('renewed_at')
            ->lockForUpdate()
            ->orderByDesc('id')
            ->first();
        if ($renewal === null) {
            return null;
        }

        /** @var Invoice|null $invoice */
        $invoice = Invoice::query()->whereKey($renewal->invoice_id)->lockForUpdate()->first();
        if ($invoice === null || ! $invoice->canPay()) {
            return null;
        }

        $existingItem = $invoice->items()
            ->where('type', 'renewal')
            ->where('related_id', $service->id)
            ->first();

        if ($existingItem === null) {
            return null;
        }

        $existingBilling = $existingItem->data['billing'] ?? null;
        $bills = $existingBilling === null ? self::isRecordedFor($renewal, $service, $requestedBilling) : $existingBilling === $requestedBilling;

        return $bills ? $invoice : null;
    }

    /** The cycle that a renewal line is billed for: the one it names, else the one of its recorded period. */
    public static function billedCycle(InvoiceItem $line, Service $service): string
    {
        if (isset($line->data['billing'])) {
            return $line->data['billing'];
        }
        // The row of an invoice that failed or was replaced is deleted, and still tells what that invoice bills.
        $renewal = ServiceRenewals::withTrashed()->where('invoice_id', $line->invoice_id)->where('service_id', $service->id)->latest('id')->first();
        $cycles = array_diff(app(RecurringService::class)->getRecurringTypes(), ['onetime']);

        return collect($cycles)->first(fn (string $cycle) => self::isRecordedFor($renewal, $service, $cycle)) ?? $service->billing;
    }

    /** A renewal line that names no cycle bills the one its recorded dates tell. The recorded end is two cycles away, not one. */
    private static function isRecordedFor(?ServiceRenewals $renewal, Service $service, string $billing): bool
    {
        // Two equal dates are written by InvoiceService only: an extension may record an end one cycle away.
        if (! $renewal?->end_date || ! $renewal->next_billing_on?->equalTo($renewal->end_date)) {
            return false;
        }
        $recurring = app(RecurringService::class);

        return $renewal->end_date->equalTo($recurring->addFrom($recurring->addFrom($service->expires_at->copy(), $billing), $billing));
    }

    /**
     * Cancel any pending renewal row + its invoice for this service so a
     * fresh renewal can be created without tripping the partial unique
     * `pending_lock_key`. Safe to call when there is nothing pending.
     *
     * @return Collection<int, Invoice> the invoices closed
     */
    private static function cancelStalePendingRenewals(Service $service, string $requestedBilling): Collection
    {
        $closed = new Collection;
        $renewals = ServiceRenewals::query()
            ->where('service_id', $service->id)
            ->where('status', ServiceRenewals::STATUS_PENDING)
            ->whereNull('renewed_at')
            ->lockForUpdate()
            ->get();

        foreach ($renewals as $renewal) {
            $invoice = Invoice::find($renewal->invoice_id);
            if ($invoice !== null && $invoice->canPay() && $invoice->stopBilling($service)) {
                $closed->push($invoice);
            }
            $renewal->status = ServiceRenewals::STATUS_CANCELLED;
            $renewal->save();
            $renewal->delete(); // soft delete → frees pending_lock_key
        }

        if ($service->invoice_id !== null) {
            $linked = Invoice::find($service->invoice_id);
            if ($linked === null || ! $linked->canPay()) {
                $service->update(['invoice_id' => null]);
            }
        }

        return $closed;
    }

    /**
     * @return Service|Upgrade
     *
     * @throws \WrongPaymentException
     */
    public static function upgradeService(Service $service, Product $product, string $type)
    {
        if ($type == UpgradeDTO::MODE_INVOICE) {
            $invoice = InvoiceService::createInvoiceFromUpgrade($service, $product);

            return $invoice;
        } elseif ($type == UpgradeDTO::MODE_NO_INVOICE) {
            InvoiceService::refuseAnotherUpgradeOf($service);
            $dto = new UpgradeDTO($service);
            $upgrade = $dto->createUpgrade($product);
            $result = $upgrade->deliver();
            if (! $result->success) {
                throw new ExternalApiException($result->message);
            }

            return $upgrade;
        } else {
            throw new \WrongPaymentException('Invalid upgrade type');
        }
    }
}
