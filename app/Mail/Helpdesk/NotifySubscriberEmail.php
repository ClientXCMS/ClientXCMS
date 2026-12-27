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
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class NotifySubscriberEmail extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    private bool $firstMessage;

    private string $message;

    private SupportTicket $ticket;

    public function __construct(SupportTicket $ticket, string $message, bool $firstMessage = false)
    {
        $this->ticket = $ticket;
        $this->message = $message;
        $this->firstMessage = $firstMessage;
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return $this->firstMessage
            ? $this->firstMessageMail($notifiable)
            : $this->replyMessageMail($notifiable);
    }

    public function firstMessageMail($notifiable): MailMessage
    {
        $ticketUrl = route('admin.helpdesk.tickets.show', $this->ticket);

        return EmailTemplate::getMailMessage('support_admin_ticket_created', $ticketUrl, [
            'ticket' => $this->ticket,
            'message' => $this->message,
        ], $notifiable);

    }

    public function replyMessageMail($notifiable): MailMessage
    {
        $ticketUrl = route('admin.helpdesk.tickets.show', $this->ticket);

        return EmailTemplate::getMailMessage('support_admin_ticket_reply', $ticketUrl, [
            'ticket' => $this->ticket,
            'message' => $this->message,
        ], $notifiable);
    }
}
