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
    // Route names whose page and form ask for the captcha; an extension may also declare a plain URL.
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
        $declared = app('extension')->getProtectedRoutes();
        // The router decides, not the spelling of the URL (/index.php/login). A route name protects its URI, so the form posting back to a named page is covered too.
        $protectedUris = collect(self::PROTECTED_ROUTES)->merge($declared)->map(fn ($name) => Route::getRoutes()->getByName($name)?->uri())->filter();
        if ($protectedUris->containsStrict($request->route()?->uri())) {
            return true;
        }
        // Paths only: generated URLs follow APP_URL, whatever Host or scheme the request carries. The part before the route (sub folder, index.php) is not compared.
        $roots = collect([$request->getBaseUrl(), $request->getBasePath(), (string) parse_url(url('/'), PHP_URL_PATH)])
            ->map(fn ($root) => rtrim($root, '/').'/')->sortByDesc(fn ($root) => strlen($root));

        return $declared->filter(fn ($url) => str_contains($url, '/'))->contains(function ($url) use ($request, $roots) {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $root = $roots->first(fn ($root) => str_starts_with($path, $root), '/');

            return trim(substr($path, strlen($root)), '/') === trim($request->decodedPath(), '/');
        });
    }
}
