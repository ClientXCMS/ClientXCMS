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
use App\Models\Provisioning\ServiceRenewals;

class RenewServiceListerner
{
    public function handle(InvoiceCompleted $event): void
    {
        $invoice = $event->invoice;
        foreach ($invoice->items as $item) {
            if ($item->type == 'renewal' && $item->delivered_at == null) {
                $item->whileReservedForDelivery(function () use ($item) {
                    $service = $item->relatedType();
                    if ($service) {
                        $item->renewService($service);
                    }
                    $item->delivered_at = now();
                    $item->save();
                    ServiceRenewals::markRenewed($item);
                });
            }
        }
    }
}
