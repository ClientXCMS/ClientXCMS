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

namespace App\Observers;

use App\Models\Billing\CustomItem;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Services\Store\TaxRateResolver;

class InvoiceItemObserver
{
    public function saving(InvoiceItem $model): void
    {
        if ($model->isDirty('data')) {
            $model->data = InvoiceItem::protectData($model->data);
        }
    }

    public function creating(InvoiceItem $model): void
    {
        if (blank($model->operation_category)) {
            $model->operation_category = setting('billing_operation_category', 'services');
        }
        $model->vat_rate ??= $this->rateOf($model);
        if ((float) $model->vat_rate === 0.0 && blank($model->tax_category)) {
            $model->tax_category = 'zero';
        }
    }

    public function deleting(InvoiceItem $model)
    {
        if ($model->invoice?->isElectronicallyLocked()) {
            throw new \LogicException('Items on an issued invoice cannot be deleted.');
        }
        InvoiceLog::log($model->invoice, InvoiceLog::REMOVE_LINE, ['name' => $model->name]);
    }

    public function created(InvoiceItem $model)
    {
        InvoiceLog::log($model->invoice, InvoiceLog::ADD_LINE, ['name' => $model->name]);
    }

    public function deleted(InvoiceItem $item)
    {
        if ($item->type == 'renewal') {
            $service = Service::find($item->related_id);
            $service->update(['invoice_id' => null]);
        }
        if ($item->type == CustomItem::CUSTOM_ITEM) {
            CustomItem::find($item->related_id)->delete();
        }
    }

    public function updating(InvoiceItem $item)
    {
        $allowed = ['delivered_at', 'cancelled_at', 'refunded_at', 'updated_at'];
        if ($item->invoice?->isElectronicallyLocked() && array_diff(array_keys($item->getDirty()), $allowed) !== []) {
            throw new \LogicException('Items on an issued invoice are immutable.');
        }
        if ($item->isDirty(['unit_price_ht', 'unit_price_ttc', 'unit_setup_ht', 'unit_setup_ttc']) && ! $item->isDirty('vat_rate')) {
            $item->vat_rate = $this->rateOf($item);
            if (in_array($item->tax_category, ['standard', 'zero'], true)) {
                $item->tax_category = (float) $item->vat_rate === 0.0 ? 'zero' : 'standard';
            }
        }
        if ($item->type == CustomItem::CUSTOM_ITEM) {
            $customItem = CustomItem::find($item->related_id);
            if ($customItem == null) {
                return;
            }
            $customItem->update($item->only('name', 'description', 'unit_price_ht', 'unit_setup_ht'));
        }
    }

    // An extension writes amounts without a rate: a line written without tax, or at the rate of an older quote, keeps the rate its amounts say.
    private function rateOf(InvoiceItem $item): float
    {
        $ht = (float) $item->unit_price_ht + (float) $item->unit_setup_ht;
        $ttc = (float) $item->unit_price_ttc + (float) $item->unit_setup_ttc;
        foreach ([$item->vat_rate, app(TaxRateResolver::class)->percentFor($item->invoice?->customer)] as $rate) {
            // Two amounts of a line, each rounded to the cent.
            if ($rate !== null && abs($ttc - $ht * (1 + (float) $rate / 100)) < 0.011) {
                return (float) $rate;
            }
        }

        return $ht > 0 ? round(($ttc - $ht) / $ht * 100, 4) : 0;
    }
}
