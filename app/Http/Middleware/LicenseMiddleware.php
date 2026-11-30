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
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Never blocks: CLIENTXCMS runs without a linked account. When one is linked,
 * the license is refreshed here (cached 24h by LicenseCache) so paid extensions
 * stay activable; failures surface on the dashboard instead of a 401 wall.
 */
class LicenseMiddleware
{
    public const ERROR_CACHE_KEY = 'license_check_error';

    private const BACKOFF_CACHE_KEY = 'license_check_backoff';

    /**
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (is_installed() && ! $request->is('licensing/return')) {
            $this->refreshLicense();
        }

        return $next($request);
    }

    private function refreshLicense(): void
    {
        // An unreachable license server would otherwise cost every request a 10s timeout.
        if (! app('license')->isLinked() || Cache::has(self::BACKOFF_CACHE_KEY)) {
            return;
        }
        try {
            app('license')->getLicense();
            Cache::forget(self::ERROR_CACHE_KEY);
        } catch (\Throwable $e) {
            Cache::put(self::ERROR_CACHE_KEY, $e->getMessage(), now()->addDay());
            Cache::put(self::BACKOFF_CACHE_KEY, true, now()->addHour());
        }
    }
}
