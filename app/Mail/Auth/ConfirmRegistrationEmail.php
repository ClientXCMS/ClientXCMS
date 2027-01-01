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

namespace App\Mail\Auth;

use App\Mail\Account\EmailAddressNotifiable;
use App\Models\Admin\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ConfirmRegistrationEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly EmailAddressNotifiable $recipient, public readonly string $plainToken) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = EmailTemplate::getMailMessage('register_confirm', route('register.confirm', $this->plainToken), [], $this->recipient);
        $mail->metadata('disable_save', true);

        return $mail;
    }
}
