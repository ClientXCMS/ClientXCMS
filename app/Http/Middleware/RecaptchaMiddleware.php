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

    private function getProtectedUrls()
    {
        return array_merge([
            route('login'),
            route('register'),
            route('password.request'),
            route('auth.2fa'),
            route('admin.login'),
            route('admin.password.request'),
            route('admin.auth.2fa'),
            route('front.store.basket.checkout'),
        ], app('extension')->getProtectedRoutes()->all());
    }

    private function isCaptchaIsUsable(Request $request): bool
    {
        if (setting('captcha_driver', 'none') == 'none') {
            return false;
        }
        if ($request->method() == 'GET') {
            return false;
        }
        // A declared route name protects its URI, so the form posting back to a declared page is covered too.
        $declaredUris = app('extension')->getProtectedRoutes()->map(fn ($name) => Route::getRoutes()->getByName($name)?->uri())->filter();
        if ($declaredUris->containsStrict($request->route()?->uri())) {
            return true;
        }
        // Paths only: generated URLs follow APP_URL, whatever Host or scheme the request carries.
        $protectedPaths = array_map(fn ($url) => parse_url($url, PHP_URL_PATH), $this->getProtectedUrls());
        if (! in_array(rawurldecode(parse_url($request->url(), PHP_URL_PATH)), $protectedPaths, true)) {
            return false;
        }

        return true;
    }
}
