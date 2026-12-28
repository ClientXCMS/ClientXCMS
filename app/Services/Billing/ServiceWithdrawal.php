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
    public function withdraw(Invoice $invoice, Service $service): bool
    {
        return DB::transaction(function () use ($invoice, $service) {
            // The locked row, not the snapshot of the transaction, tells whether a payment was confirmed meanwhile.
            $stored = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $invoice->setRawAttributes($stored->getAttributes(), true)->unsetRelation('items');
            $lines = $this->linesOf($invoice, $service);
            if ($lines->isEmpty() || ! $invoice->canPay() || $invoice->isBeingPaid() || $invoice->items->contains(fn (InvoiceItem $line) => $line->delivered_at !== null)) {
                return false;
            }
            $invoice->isElectronicallyLocked() ? $this->replace($invoice, $service, $lines) : $this->remove($invoice, $service, $lines);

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

    private function remove(Invoice $invoice, Service $service, Collection $lines): void
    {
        $lines->each->delete();
        ServiceRenewals::cancelPendingForInvoice($invoice->id, $service->id);
        $service->upgrades()->where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
        $invoice->unsetRelation('items')->recalculate();
        // The customer paid from the balance more than the rest is worth.
        if (round((float) $invoice->total, 2) <= 0) {
            $invoice->returnInstalments();
        }
    }

    /** The lines of an issued invoice are final: it closes, and the rest of it is due on a new one. */
    private function replace(Invoice $invoice, Service $service, Collection $lines): void
    {
        $kept = $invoice->items->whereNotIn('id', $lines->pluck('id'));
        $services = Service::where('invoice_id', $invoice->id)->whereKeyNot($service->id)->pluck('id');
        $renewals = ServiceRenewals::withTrashed()->where('invoice_id', $invoice->id)->whereIn('service_id', $kept->where('type', 'renewal')->pluck('related_id'))->whereNull('renewed_at')->get();
        $rest = $invoice->replicate(['uuid', 'invoice_number', 'issued_at', 'billing_snapshot', 'pdf_sha256', 'paid_at', 'external_id', 'payment_method_id', 'fees'])
            ->fill(['status' => Invoice::STATUS_PENDING, 'balance' => 0, 'invoice_number' => Invoice::generateInvoiceNumber()]);
        $rest->save();
        $this->copyLines($kept, $rest);
        $invoice->cancel();
        $renewals->each(fn (ServiceRenewals $renewal) => $this->copyRenewal($renewal, $rest));
        Upgrade::where('invoice_id', $invoice->id)->where('service_id', '!=', $service->id)->update(['invoice_id' => $rest->id]);
        Service::whereKey($services)->update(['invoice_id' => $rest->id]);
        $rest->unsetRelation('items')->recalculate();
        $invoice->markReplacedBy($rest);
        event(new InvoiceCreated($rest));
    }

    private function copyLines(Collection $lines, Invoice $rest): void
    {
        $copies = [];
        foreach ($lines->sortBy(fn (InvoiceItem $line) => $line->parent_id !== null) as $line) {
            $copy = $line->replicate();
            $copy->forceFill(['invoice_id' => $rest->id, 'parent_id' => $copies[$line->parent_id] ?? null, 'cancelled_at' => null, 'created_at' => $line->created_at]);
            if ($line->type === CustomItem::CUSTOM_ITEM && ($item = CustomItem::find($line->related_id)) !== null) {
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
