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

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/client';

    public const ADMIN_HOME = '/admin/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });
        RateLimiter::for('passkey-login', fn (Request $request) => Limit::perMinute(12)->by($request->ip()));
        RateLimiter::for('passkey-confirm', fn (Request $request) => Limit::perMinute(6)->by(($request->user('web')?->getAuthIdentifier() ?? $request->ip()).'|'.$request->ip()));
        RateLimiter::for('passkey-management', fn (Request $request) => Limit::perMinute(6)->by(($request->user('web')?->getAuthIdentifier() ?? $request->ip()).'|'.$request->ip()));
        // Named so each action keeps its own counter, shared by the web form and the client API.
        RateLimiter::for('register', fn (Request $request) => Limit::perMinutes(10, 5)->by($request->ip()));
        RateLimiter::for('password-email', fn (Request $request) => Limit::perMinutes(10, 5)->by($request->ip()));
        RateLimiter::for('password-store', fn (Request $request) => Limit::perMinutes(10, 10)->by($request->ip()));
        RateLimiter::for('admin-password-email', fn (Request $request) => Limit::perMinutes(10, 5)->by($request->ip()));
        RateLimiter::for('admin-password-store', fn (Request $request) => Limit::perMinutes(10, 10)->by($request->ip()));
        RateLimiter::for('gdpr-export', fn (Request $request) => Limit::perDay(3)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        // Every basket route that accepts a coupon shares this budget; requests without one are not counted.
        RateLimiter::for('basket-coupon', fn (Request $request) => $request->has('coupon') ? Limit::perMinutes(10, 10)->by($request->ip()) : Limit::none());
        // Keyed by account, not address: every TOTP, password or secret answer check of one account, sign-in included, shares this budget.
        RateLimiter::for('profile-secret', fn (Request $request) => Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('payment-method-add', fn (Request $request) => Limit::perMinutes(10, 5)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('ticket-status', fn (Request $request) => Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('ticket-message', fn (Request $request) => Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('admin-profile-secret', fn (Request $request) => Limit::perMinute(6)->by($request->user('admin')?->getAuthIdentifier() ?? $request->ip()));
        Route::middleware(['api', 'auth:sanctum', \App\Http\Middleware\AuthorizeApplicationApi::class])
            ->prefix('api/application')
            ->name('api.application.')
            ->group(base_path('routes/api-application.php'));
        Route::middleware('api')
            ->prefix('api/client')
            ->name('api.client.')
            ->group(base_path('routes/api-client.php'));
        Route::middleware(['web', 'admin'])
            ->prefix(admin_prefix())
            ->name('admin.')
            ->group(base_path('routes/admin.php'));
        if (! is_installed()) {
            Route::middleware('web')
                ->prefix('install')
                ->name('install.')
                ->group(base_path('routes/install.php'));
        }
        Route::middleware('web')
            ->group(base_path('routes/web.php'));
    }
}
