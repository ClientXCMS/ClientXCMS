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
