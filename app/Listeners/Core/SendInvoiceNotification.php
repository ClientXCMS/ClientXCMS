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
use App\Events\Core\Invoice\InvoiceCreated;
use App\Mail\Invoice\InvoicePaidEmail;
use App\Models\Billing\Invoice;
use Illuminate\Notifications\RoutesNotifications;

class SendInvoiceNotification
{
    use RoutesNotifications;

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
     * @param  InvoiceCreated|InvoiceCompleted  $event
     */
    public function handle($event): void
    {
        if ($event instanceof InvoiceCreated) {
            $this->sendInvoiceCreatedNotification($event->invoice);
        } elseif ($event instanceof InvoiceCompleted) {
            $this->sendInvoiceCompletedNotification($event->invoice);
        }
    }

    private function sendInvoiceCreatedNotification(Invoice $invoice): void
    {
        if ($invoice->status != Invoice::STATUS_DRAFT) {
            $invoice->notifyCustomer();
        }
    }

    private function sendInvoiceCompletedNotification(Invoice $invoice): void
    {
        $invoice->notifyCustomer(InvoicePaidEmail::class);
    }
}
