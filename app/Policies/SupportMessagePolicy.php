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
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Auth\Access\Response;

class SupportMessagePolicy
{
    /** The author of the message, in the ticket it belongs to. */
    public function update(Customer $customer, SupportMessage $message, SupportTicket $ticket): Response
    {
        return $message->customer_id === $customer->id && $message->ticket_id === $ticket->id ? Response::allow() : Response::denyAsNotFound();
    }
}
