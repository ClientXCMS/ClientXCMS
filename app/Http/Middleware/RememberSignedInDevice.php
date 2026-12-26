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

namespace App\Http\Middleware;

use App\Services\Auth\KnownDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/** A device with an open session is a known device of the account, however the session was opened. */
class RememberSignedInDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        foreach (['web' => 'autologin_customer', 'admin' => 'autologin_admin'] as $guard => $marker) {
            $account = Auth::guard($guard)->hasUser() ? Auth::guard($guard)->user() : null;
            // A session opened for the account by somebody else says nothing about its owner's device.
            if ($account === null || (string) $request->session()->get($marker) === (string) $account->getAuthIdentifier()) {
                continue;
            }
            if (KnownDevice::nonce($request, $account) === null && ! Cookie::hasQueued(KnownDevice::cookieName($account))) {
                KnownDevice::remember($account);
            }
        }

        return $response;
    }
}
