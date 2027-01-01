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

namespace App\Notifications\Account;

use App\Models\Admin\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Pre-purge reminder for inactive accounts. Sent at D-30,
 * D-7 and D-1 by {@see \App\Console\Commands\Purge\PurgeInactiveAccountsCommand}.
 *
 * The mail uses the standard Notification channel so operators that
 * have customised the email layout (notifications::custom view) keep
 * their branding. The CTA points to /login so the customer can prove
 * activity and reset the timer.
 */
class AccountPurgeReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $daysLeft) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $appName = config('app.name', 'ClientXCMS');
        $loginUrl = url('/login');

        return EmailTemplate::getMailMessage('account_purge_reminder', $loginUrl, [
            'days' => $this->daysLeft,
            'app' => $appName,
            'customer' => $notifiable,
        ], $notifiable);
    }
}
