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
