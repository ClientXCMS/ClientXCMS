<?php

namespace App\Billing\Items;

use App\Addons\Fund\DTO\AddFundDTO;
use App\Contracts\Billing\InvoiceItemInterface;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use Illuminate\Support\Facades\DB;

class AddFundInvoiceItem implements InvoiceItemInterface
{
    public function uuid(): string
    {
        return 'add_fund';
    }

    public function type(): string|array
    {
        return class_exists(AddFundDTO::class) ? AddFundDTO::ADD_FUND_TYPE : 'add_fund';
    }

    public function relatedType(InvoiceItem $item): mixed
    {
        if (class_exists(AddFundDTO::class)) {
            return new AddFundDTO($item->invoice_id);
        }

        return null;
    }

    public function tryDeliver(InvoiceItem $item): bool
    {
        return DB::transaction(function () use ($item) {
            // The invoice may be refunded or cancelled while its credit is being given.
            $invoice = Invoice::whereKey($item->invoice_id)->lockForUpdate()->first();
            $line = InvoiceItem::whereKey($item->id)->lockForUpdate()->first();
            if (! $line?->setRelation('invoice', $invoice)->isDeliverable()) {
                return false;
            }
            $amount = round($line->unit_price_ht * $line->quantity, 2);
            $invoice->customer->addFund($amount, 'Add funds from invoice #'.$invoice->id);
            InvoiceLog::log($invoice, InvoiceLog::CREDIT_GIVEN, ['line_id' => $line->id, 'amount' => number_format($amount, 2, '.', '').' '.$invoice->currency]);
            $item->delivered_at = now();
            $item->save();

            return true;
        });
    }
}
