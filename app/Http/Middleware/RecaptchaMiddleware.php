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

use App\Services\Auth\CaptchaVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

class RecaptchaMiddleware
{
    // Route names whose page and form ask for the captcha.
    private const PROTECTED_ROUTES = [
        'login',
        'register',
        'password.request',
        'auth.2fa',
        'admin.login',
        'admin.password.request',
        'admin.auth.2fa',
        'front.store.basket.checkout',
    ];

    public function __construct(private CaptchaVerifier $verifier) {}

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isCaptchaIsUsable($request)) {
            return $next($request);
        }
        $driver = (string) setting('captcha_driver');
        $field = CaptchaVerifier::field($driver);
        $token = $field === null ? null : $request->input($field);
        $verified = is_string($token) && $token !== '' ? $this->verifier->verify($driver, $token, $request->ip()) : false;
        if ($verified !== true) {
            return back()->with('error', __($verified === null ? 'auth.captcha.unavailable' : 'auth.captcha.invalid'));
        }

        return $next($request);
    }

    private function isCaptchaIsUsable(Request $request): bool
    {
        if (setting('captcha_driver', 'none') == 'none') {
            return false;
        }
        if ($request->method() == 'GET') {
            return false;
        }
        // The router decides, not the form of the URL. A route name protects its URI, so the form posting back to a named page is covered too.
        $protectedUris = collect(self::PROTECTED_ROUTES)->map(fn ($name) => Route::getRoutes()->getByName($name)?->uri())->filter();

        return $protectedUris->containsStrict($request->route()?->uri())
            || app('extension')->getProtectedRoutes()->contains($request->url());
    }
}
