<?php

namespace App\Billing\Items;

use App\Contracts\Billing\InvoiceItemInterface;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;

class RenewalInvoiceItem implements InvoiceItemInterface
{
    public function uuid(): string
    {
        return 'renewal';
    }

    public function type(): string|array
    {
        return 'renewal';
    }

    public function relatedType(InvoiceItem $item): mixed
    {
        return Service::find($item->related_id);
    }

    public function tryDeliver(InvoiceItem $item): bool
    {
        $service = $this->relatedType($item);
        if ($service == null) {
            throw new \Exception("Service not found for invoice item {$item->id}");
        }
        if ($item->isForEndedService()) {
            $item->logRefusedDelivery($service->id);
            throw new \Exception(__('provisioning.admin.services.delivery.terminated', ['id' => $service->id]));
        }
        $service->renew($item->data['billing'] ?? null);
        $item->delivered_at = now();
        $item->save();
        \App\Models\Provisioning\ServiceRenewals::where('invoice_id', $item->invoice_id)->update(['renewed_at' => now()]);
        ServiceService::closeInvoicesOfPaidPeriod($service, $item->invoice);

        return true;
    }
}
