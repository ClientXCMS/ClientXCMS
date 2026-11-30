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
    /**
     * Customer routes a session that still has to pass 2FA may reach: the 2FA screens themselves, and logout.
     */
    private const WEB_PENDING_ALLOWED = ['2fa', '2fa/verify', '2fa/email', '2fa/reset', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! is_installed()) {
            return $next($request);
        }
        $uri = $request->route()?->uri();

        if (auth('web')->user() && ! Session::has('autologin')) {
            $user = auth('web')->user();
            // Security: 2FA used to be enforced on client/* only. A session opened with the password alone
            // could still use /api/client/*, /oauth/authorize (SSO into the game panel), the module actions
            // (/proxmox, /pterodactyl, /pterobox), the store... It is now enforced on every route but the 2FA
            // screens themselves.
            if ($this->requiresTwoFactorValidation($user, 'web', $request->ip()) && ! in_array($uri, self::WEB_PENDING_ALLOWED, true)) {
                return $this->pendingResponse($request, 'auth.2fa');
            }
        }
        if (auth('admin')->user() && ! Session::has('autologin')) {
            $user = auth('admin')->user();
            if ($this->requiresTwoFactorValidation($user, 'admin', $request->ip())) {
                if ($request->is(admin_prefix('*'))) {
                    if ($uri !== admin_prefix('2fa') && $uri !== admin_prefix('2fa/verify') && $uri !== admin_prefix('2fa/email')) {
                        return redirect()->route('admin.auth.2fa');
                    }
                } elseif ($request->is('api/*') || ! $request->isMethodSafe() || $request->routeIs('licensing.return')) {
                    // Security: outside the admin area the staff guard is still trusted by the module
                    // actions (power, reinstall, backups...) and by the API. A staff session that has not passed
                    // 2FA must not use it there: every state-changing request and every API call is refused.
                    // licensing/return is a GET that acts on the license (OAuth code exchange) for the staff
                    // session, so it is refused too.
                    return $this->pendingResponse($request, 'admin.auth.2fa');
                }
            }
        }

        return $next($request);
    }

    private function pendingResponse(Request $request, string $route): Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => 'Two-factor authentication required.'], 403);
        }

        return redirect()->route($route);
    }

    private function requiresTwoFactorValidation(object $user, string $guard, ?string $ip): bool
    {
        $needs = $user->twoFactorRequirements($guard, $ip);

        return ($needs['totp'] || $needs['email']) && ! $user->twoFactorVerified();
    }
}
