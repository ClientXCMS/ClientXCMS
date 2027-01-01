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
use App\Services\Billing\InvoiceService;

class CreateServiceListener
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(InvoiceCompleted $event): void
    {
        $invoice = $event->invoice;
        foreach ($invoice->items as $item) {
            if ($item->cancelled_at !== null) {
                continue;
            }
            try {
                if ($item->type == 'service' && $item->delivered_at !== null) {
                    // Paid again after its delivery: nothing is created, and the team is told when the service has ended since.
                    $ended = Service::withTrashed()->whereKey(explode(',', (string) $item->getMetadata('services')))->get()->first->isTerminated();
                    if ($ended) {
                        $item->logRefusedDelivery($ended->id);
                    }

                    continue;
                }
                if ($item->type == 'service') {
                    InvoiceService::createServicesFromInvoiceItem($invoice, $item);
                }
            } catch (\Throwable $e) {
                // The payment is settled: invoices:delivery takes this line again, the next ones and the other listeners go on.
                report($e);
            }
        }
    }
}
