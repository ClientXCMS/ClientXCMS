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

namespace App\Mail\Auth;

use App\Http\Middleware\UseApplicationUrl;
use App\Models\Admin\Admin;
use App\Models\Admin\EmailTemplate;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Str;

class ResetPasswordEmail extends ResetPassword implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use Queueable;

    public function toMail($notifiable)
    {
        $route = $notifiable instanceof Admin ? 'admin.password.reset' : 'password.reset';
        // Rebased on APP_URL even when no origin is forced: the Host of this unauthenticated request must never receive the token.
        $resetUrl = rtrim(UseApplicationUrl::origin(), '/').Str::after(route($route, [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]), url('/'));
        $mail = EmailTemplate::getMailMessage('reset', $resetUrl, ['count' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'), 'customer' => $notifiable], $notifiable);
        $mail->metadata('disable_save', true);

        return $mail;
    }
}
