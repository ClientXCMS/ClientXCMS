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
use Illuminate\Support\Facades\Route;
use ReCaptcha\ReCaptcha;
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

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $driver = setting('captcha_driver', 'none');
        if (! $this->isCaptchaIsUsable($request)) {
            return $next($request);
        } else {
            if (! $this->verifyIsValidate($request, $driver)) {
                return back()->with('error', 'Invalid captcha');
            }
        }
        if ($driver == 'recaptcha') {
            $recaptcha = new ReCaptcha(setting('captcha_secret_key'));
            $response = $recaptcha->verify($request->input('g-recaptcha-response'), $request->ip());
            if (! $response->isSuccess()) {
                return back()->with('error', 'Invalid captcha');
            }
        }
        if ($driver == 'hcaptcha' || $driver == 'cloudflare') {
            if (! $this->verifyCaptcha($request)) {
                return back()->with('error', 'Invalid captcha');
            }
        }

        return $next($request);
    }

    private function verifyCaptcha(Request $request)
    {
        $key = setting('captcha_secret_key');
        $postKey = $key == 'hcaptcha' ? 'h-captcha-response' : 'cf-turnstile-response';
        $url = $key == 'hcaptcha' ? 'hcaptcha.com' : 'challenges.cloudflare.com/turnstile/v0';

        $code = $request->input($postKey);
        if (! $code) {
            return false;
        }
        $response = \Http::asForm()->post("https://$url/siteverify", [
            'secret' => $key,
            'response' => $code,
        ]);

        return $response->successful() && $response->json('success');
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

    private function verifyIsValidate(Request $request, string $driver)
    {
        if ($driver == 'recaptcha') {
            return $request->has('g-recaptcha-response');
        }
        if ($driver == 'hcaptcha' || $driver == 'cloudflare') {
            $key = $driver == 'hcaptcha' ? 'h-captcha-response' : 'cf-turnstile-response';

            return $request->has($key);
        }

        return false;
    }
}
