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

use App\Models\Admin\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RegistrationAttemptEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public function via($notifiable): array
    {
        return ['mail'];
    }

    // No button: the warning only informs, the owner signs in or resets the password from the site itself.
    public function toMail($notifiable): MailMessage
    {
        $mail = EmailTemplate::getMailMessage('register_attempt', '', [], $notifiable);
        $mail->metadata('disable_save', true);

        return $mail;
    }
}
