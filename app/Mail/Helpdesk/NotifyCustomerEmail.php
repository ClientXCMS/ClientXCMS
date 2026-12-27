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

namespace App\Mail\Helpdesk;

use App\Models\Admin\EmailTemplate;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class NotifyCustomerEmail extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    private string $message;

    private SupportTicket $ticket;

    public function __construct(SupportTicket $ticket, string $message)
    {
        $this->ticket = $ticket;
        $this->message = $message;
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        $ticketUrl = route('front.support.show', $this->ticket->id);

        return EmailTemplate::getMailMessage('support_customer_ticket_reply', $ticketUrl, [
            'ticket' => $this->ticket,
            'message' => (string) $this->message,
        ], $notifiable);
    }
}
