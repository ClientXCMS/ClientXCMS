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

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

class Validate2FAMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! is_installed()) {
            return $next($request);
        }
        if (auth('web')->user() && ! $this->openedByStaff('autologin_customer', auth('web')->id())) {
            $user = auth('web')->user();
            if ($this->requiresTwoFactorValidation($user, 'web', $request->ip()) && ($request->is('client/*') || $request->is('client'))) {
                if ($request->route()->uri() !== '2fa' && $request->route()->uri() !== '2fa/verify' && $request->route()->uri() !== '2fa/email') {
                    return redirect()->route('auth.2fa');
                }
            }
        }
        if (auth('admin')->user() && ! $this->openedByStaff('autologin_admin', auth('admin')->id())) {
            $user = auth('admin')->user();
            if ($this->requiresTwoFactorValidation($user, 'admin', $request->ip()) && $request->is(admin_prefix('*'))) {
                if ($request->route()->uri() !== admin_prefix('2fa') && $request->route()->uri() !== admin_prefix('2fa/verify') && $request->route()->uri() !== admin_prefix('2fa/email')) {
                    return redirect()->route('admin.auth.2fa');
                }
            }
        }

        return $next($request);
    }

    // Each marker names the account it opens without a code ("log in as customer", sign-in link of the console).
    private function openedByStaff(string $marker, int|string|null $id): bool
    {
        return Session::has($marker) && (string) Session::get($marker) === (string) $id;
    }

    private function requiresTwoFactorValidation(object $user, string $guard, ?string $ip): bool
    {
        $needs = $user->twoFactorRequirements($guard, $ip);

        return ($needs['totp'] || $needs['email']) && ! $user->twoFactorVerified();
    }
}
