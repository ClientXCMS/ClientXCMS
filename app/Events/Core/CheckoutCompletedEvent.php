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

namespace App\Events\Core;

use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CheckoutCompletedEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public Basket $basket;

    public Invoice $invoice;

    public function __construct(Basket $basket, Invoice $invoice)
    {
        $this->basket = $basket;
        $this->invoice = $invoice;
    }
}
