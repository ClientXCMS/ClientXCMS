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

namespace App\DTO\Core\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Models\Billing\Invoice;

class GatewayPayInvoiceResultDTO
{
    public bool $success;

    public string $message;

    public Invoice $invoice;

    public PaymentMethodSourceDTO $sourceDTO;

    /** Accepted by the provider, but the money comes later (direct debit): the invoice is not paid yet. */
    public bool $pending;

    public function __construct(bool $success, string $message, Invoice $invoice, PaymentMethodSourceDTO $sourceDTO, bool $pending = false)
    {
        $this->pending = $pending;
        $this->success = $success;
        $this->message = $message;
        $this->invoice = $invoice;
        $this->sourceDTO = $sourceDTO;
    }
}
