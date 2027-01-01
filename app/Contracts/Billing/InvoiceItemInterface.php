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

namespace App\Contracts\Billing;

use App\Models\Billing\InvoiceItem;

interface InvoiceItemInterface
{
    public function uuid(): string;

    public function type(): string|array;

    /**
     * Get the related type for the invoice item
     */
    public function relatedType(InvoiceItem $item): mixed;

    /**
     * Try to deliver the invoice item
     */
    public function tryDeliver(InvoiceItem $item): bool;
}
