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

namespace App\Services\Billing;

use App\Events\Core\Invoice\InvoiceCreated;
use App\Models\Billing\CustomItem;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Takes a service off an unpaid invoice that bills something else too: the customer then owes, for the rest, what an invoice of these lines alone comes to. */
class ServiceWithdrawal
{
    /** False when the invoice stays as it is: it is being paid, or a part of it is delivered. */
    public function withdraw(Invoice $invoice, Service $service, bool $evenOnPage = false): bool
    {
        return DB::transaction(function () use ($invoice, $service, $evenOnPage) {
            $invoice->refreshLocked();
            $lines = $this->linesOf($invoice, $service);
            if ($lines->isEmpty() || ! $invoice->canPay() || ($evenOnPage ? $invoice->hasPaymentTaken() : $invoice->isBeingPaid()) || $invoice->items->contains(fn (InvoiceItem $line) => $line->delivered_at !== null)) {
                return false;
            }
            $this->replace($invoice, $service, $lines);

            return true;
        });
    }

    /** @return Collection<int, InvoiceItem> its renewal, its upgrades and their options */
    private function linesOf(Invoice $invoice, Service $service): Collection
    {
        $upgrades = $service->upgrades()->pluck('id');
        $lines = $invoice->items->filter(fn (InvoiceItem $line) => ($line->type === 'renewal' && $line->related_id === $service->id)
            || ($line->type === 'upgrade' && $upgrades->contains($line->related_id)));

        return $lines->merge($invoice->items->whereIn('parent_id', $lines->pluck('id')));
    }

    /** The invoice closes, and the rest of it is due on a new one. */
    private function replace(Invoice $invoice, Service $service, Collection $lines): void
    {
        $kept = $invoice->items->whereNotIn('id', $lines->pluck('id'));
        $services = Service::where('invoice_id', $invoice->id)->whereKeyNot($service->id)->pluck('id');
        $renewals = ServiceRenewals::withTrashed()->where('invoice_id', $invoice->id)->whereIn('service_id', $kept->where('type', 'renewal')->pluck('related_id'))->whereNull('renewed_at')->get();
        // Read first: as a line closes, its custom item takes the name of the line.
        $customItems = CustomItem::findMany($kept->where('type', CustomItem::CUSTOM_ITEM)->pluck('related_id'))->keyBy('id');
        $invoice->cancel();
        $kept = $kept->reject(fn (InvoiceItem $line) => $this->isWaived($line));
        if ($kept->isEmpty()) {
            return;
        }
        $rest = $invoice->replicate(['uuid', 'invoice_number', 'issued_at', 'billing_snapshot', 'pdf_sha256', 'paid_at', 'external_id', 'payment_method_id', 'fees'])
            ->fill(['status' => Invoice::STATUS_PENDING, 'balance' => 0, 'invoice_number' => Invoice::generateInvoiceNumber()]);
        $rest->save();
        $this->copyLines($kept, $rest, $customItems);
        $renewals->each(fn (ServiceRenewals $renewal) => $this->copyRenewal($renewal, $rest));
        Upgrade::where('invoice_id', $invoice->id)->where('service_id', '!=', $service->id)->update(['invoice_id' => $rest->id]);
        Service::whereKey($services)->update(['invoice_id' => $rest->id]);
        $rest->unsetRelation('items')->recalculate();
        $invoice->markReplacedBy($rest);
        // Announced once everything is recorded, unless another service was taken off it meanwhile.
        DB::afterCommit(fn () => $rest->refresh()->canPay() && event(new InvoiceCreated($rest)));
    }

    /** An extension can waive what it billed as the invoice closes, like a late fee. Without its extension, a line stays due. */
    private function isWaived(InvoiceItem $line): bool
    {
        $billed = rescue(fn () => $line->relatedType(), report: false);

        return is_object($billed) && method_exists($billed, 'isWaived') && $billed->isWaived();
    }

    private function copyLines(Collection $lines, Invoice $rest, Collection $customItems): void
    {
        $copies = [];
        foreach ($lines->sortBy(fn (InvoiceItem $line) => $line->parent_id !== null) as $line) {
            $copy = $line->replicate();
            $copy->forceFill(['invoice_id' => $rest->id, 'parent_id' => $copies[$line->parent_id] ?? null, 'cancelled_at' => null, 'created_at' => $line->created_at]);
            if ($line->type === CustomItem::CUSTOM_ITEM && ($item = $customItems->get($line->related_id)) !== null) {
                $copy->related_id = tap($item->replicate())->save()->id;
            }
            $copy->save();
            $line->metadata->each(fn ($metadata) => $copy->attachMetadata($metadata->key, $metadata->value));
            $copies[$line->id] = $copy->id;
        }
    }

    /** A failed invoice had closed the renewals it bills: they wait for a payment again, unless another invoice bills them since. */
    private function copyRenewal(ServiceRenewals $renewal, Invoice $rest): void
    {
        $status = $renewal->status === ServiceRenewals::STATUS_WITH_UPGRADE ? $renewal->status : ServiceRenewals::STATUS_PENDING;
        if ($status === ServiceRenewals::STATUS_PENDING && ServiceRenewals::where('service_id', $renewal->service_id)->where('status', $status)->exists()) {
            return;
        }
        $renewal->replicate(['pending_lock_key', 'deleted_at'])->fill(['invoice_id' => $rest->id, 'status' => $status])->save();
    }
}
