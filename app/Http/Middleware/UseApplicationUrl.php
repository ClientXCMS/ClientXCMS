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
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class UseApplicationUrl
{
    public static function origin(): string
    {
        $appUrl = (string) config('app.url');

        // The "client area domain" setting may store APP_URL without a scheme.
        return Str::startsWith($appUrl, ['http://', 'https://']) ? $appUrl : 'https://'.$appUrl;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $appUrl = (string) config('app.url');
        $origin = self::origin();
        $host = parse_url($origin, PHP_URL_HOST);
        // Left to the request while installing or while APP_URL is still the localhost placeholder of .env.example, so an unconfigured site keeps working.
        if (is_installed() && $host && $host !== 'localhost') {
            URL::useOrigin($origin);
            if (str_starts_with($appUrl, 'https://')) {
                URL::forceScheme('https');
            }
        }

        return $next($request);
    }
}
