<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Listeners\Core;

use App\Events\Core\Invoice\InvoiceCompleted;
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
     *
     * @throws \Exception
     */
    public function handle(InvoiceCompleted $event): void
    {
        $invoice = $event->invoice;
        foreach ($invoice->items as $item) {
            if ($item->cancelled_at !== null) {
                continue;
            }
            if ($item->type == 'service') {
                $item->whileReservedForDelivery(fn () => InvoiceService::createServicesFromInvoiceItem($invoice, $item));
            }
        }
    }
}
