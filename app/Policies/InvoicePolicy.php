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

namespace App\Policies;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use Illuminate\Auth\Access\Response;

class InvoicePolicy
{
    /** The owner, or a sub-user who was given this permission on the invoices of the account. */
    public function access(Customer $customer, Invoice $invoice, string $permission = 'invoice.show'): Response
    {
        return $customer->hasInvoicePermission($invoice, $permission) ? Response::allow() : Response::denyAsNotFound();
    }

    /** The owner alone, for what is never delegated. */
    public function own(Customer $customer, Invoice $invoice): Response
    {
        return $invoice->customer_id === $customer->id && ! $invoice->isDraft() ? Response::allow() : Response::denyAsNotFound();
    }
}
