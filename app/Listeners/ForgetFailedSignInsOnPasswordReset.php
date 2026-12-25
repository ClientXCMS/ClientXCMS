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

namespace App\Listeners;

use App\Http\Requests\Admin\Auth\LoginRequest as StaffLoginRequest;
use App\Http\Requests\Auth\LoginRequest as CustomerLoginRequest;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Services\Auth\KnownDevice;
use Illuminate\Auth\Events\PasswordReset;

class ForgetFailedSignInsOnPasswordReset
{
    public function handle(PasswordReset $event): void
    {
        $request = match (true) {
            $event->user instanceof Admin => StaffLoginRequest::class,
            $event->user instanceof Customer => CustomerLoginRequest::class,
            default => null,
        };
        if ($request !== null) {
            $request::forgetAccountFailures($event->user);
            // Whoever read the mail is the owner: this device signs in next, even while others go on failing.
            KnownDevice::remember($event->user);
        }
    }
}
