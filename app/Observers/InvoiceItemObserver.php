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
        if ($model->invoice?->isElectronicallyLocked()) {
            throw new \LogicException('An issued invoice is immutable; create a credit note instead.');
        }
        if (blank($model->operation_category)) {
            $model->operation_category = setting('billing_operation_category', 'services');
        }
        $model->vat_rate ??= $model->vatRateOfAmounts();
        if ((float) $model->vat_rate === 0.0 && blank($model->tax_category)) {
            $this->categorize($model);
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
            $item->vat_rate = $item->vatRateOfAmounts();
            if (in_array($item->tax_category, ['standard', 'zero', ...InvoiceItem::UNTAXED_CATEGORIES], true)) {
                $this->categorize($item);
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

    private function categorize(InvoiceItem $item): void
    {
        $resolver = app(TaxRateResolver::class);
        $customer = $item->invoice?->customer;
        $category = match (true) {
            (float) $item->vat_rate !== 0.0 => 'standard',
            $resolver->isReverseCharged($customer) => 'reverse_charge',
            $item->operation_category === 'services' && $resolver->isOutsideUnion($customer) => 'out_of_scope',
            default => 'zero',
        };
        if (in_array($category, InvoiceItem::UNTAXED_CATEGORIES, true)) {
            $item->tax_exemption_reason = __('einvoicing.'.$category);
        } elseif (in_array($item->tax_category, InvoiceItem::UNTAXED_CATEGORIES, true)) {
            $item->tax_exemption_reason = null;
        }
        $item->tax_category = $category;
    }
}
