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

namespace App\Listeners\Core;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Provisioning\ServiceService;

class RenewServiceListerner
{
    public function handle(InvoiceCompleted $event): void
    {
        $invoice = $event->invoice;
        $upgraded = [];
        foreach ($invoice->items as $item) {
            if ($item->type == 'renewal' && $item->delivered_at == null) {
                if ($item->isForEndedService()) {
                    $item->logRefusedDelivery($item->related_id);

                    continue;
                }
                $item->whileReservedForDelivery(function () use ($item, $invoice) {
                    $service = $item->relatedType();
                    if ($service) {
                        $service->renew($item->data['billing'] ?? null);
                    }
                    $item->delivered_at = now();
                    $item->save();
                    ServiceRenewals::where('invoice_id', $invoice->id)->update([
                        'renewed_at' => now(),
                        'status' => ServiceRenewals::STATUS_PAID,
                    ]);
                    if ($service) {
                        ServiceService::closeOutdatedInvoices($service, 'service_renewed');
                    }
                });
            }
            // At payment, not at delivery: the renewal of the old product must not be paid in between.
            if ($item->type == 'upgrade' && $item->delivered_at == null && ($service = $item->relatedType()?->service) !== null) {
                ServiceService::closeOutdatedInvoices($service, 'service_upgraded');
                $upgraded[] = $service->id;
            }
        }
        $this->invoiceSuspendedServices($upgraded);
    }

    /**
     * The renewal of a service suspended for non-payment has just been closed with the price of its former product, and
     * the scheduler invoices active services only: without a new one, the customer has nothing left to pay.
     */
    private function invoiceSuspendedServices(array $ids): void
    {
        foreach (Service::whereIn('id', $ids)->where('status', Service::STATUS_SUSPENDED)->whereNull('invoice_id')->get() as $service) {
            try {
                if ($service->canRenew()) {
                    ServiceService::createRenewalInvoice($service, $service->billing);
                }
            } catch (\Exception $e) {
                report($e);
            }
        }
    }
}
