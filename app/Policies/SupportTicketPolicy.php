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
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Auth\Access\Response;

class SupportTicketPolicy
{
    /** The owner alone: a ticket is never shared with a sub-user. */
    public function own(Customer $customer, SupportTicket $ticket): Response
    {
        return $ticket->customer_id === $customer->id ? Response::allow() : Response::denyAsNotFound();
    }
}
