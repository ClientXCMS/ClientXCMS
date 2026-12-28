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
     * Customer routes a session that still has to pass 2FA may reach: the 2FA screens themselves, and logout.
     */
    private const WEB_PENDING_ALLOWED = ['2fa', '2fa/verify', '2fa/email', '2fa/reset', 'logout'];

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
        $uri = $request->route()?->uri();

        if (auth('web')->user() && ! $this->openedByStaff('autologin_customer', auth('web')->id())) {
            $user = auth('web')->user();
            // Security: enforced on every route (API, OAuth SSO, module actions), not only client/*.
            if ($this->requiresTwoFactorValidation($user, 'web', $request->ip()) && ! in_array($uri, self::WEB_PENDING_ALLOWED, true)) {
                return $this->pendingResponse($request, 'auth.2fa');
            }
        }
        if (auth('admin')->user() && ! $this->openedByStaff('autologin_admin', auth('admin')->id())) {
            $user = auth('admin')->user();
            if ($this->requiresTwoFactorValidation($user, 'admin', $request->ip())) {
                if ($request->is(admin_prefix('*'))) {
                    if ($uri !== admin_prefix('2fa') && $uri !== admin_prefix('2fa/verify') && $uri !== admin_prefix('2fa/email')) {
                        return redirect()->route('admin.auth.2fa');
                    }
                } elseif ($request->is('api/*') || ! $request->isMethodSafe() || $this->isStaffRoute($request)) {
                    // Security: module actions and the API trust the staff guard, so refuse writes, API calls and staff pages.
                    return $this->pendingResponse($request, 'admin.auth.2fa');
                }
            }
        }

        return $next($request);
    }

    // Staff routes outside the admin prefix. licensing.return is a GET that changes the license and has no "admin" middleware, since the installer uses it too.
    private function isStaffRoute(Request $request): bool
    {
        return $request->routeIs('licensing.return') || in_array('admin', $request->route()?->gatherMiddleware() ?? [], true);
    }

    // Security: each marker waives the code for the account it names only ("log in as customer", sign-in link of the console).
    private function openedByStaff(string $marker, int|string|null $id): bool
    {
        return Session::has($marker) && (string) Session::get($marker) === (string) $id;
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
