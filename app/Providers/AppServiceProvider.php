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

use App\Core\Auth\MigratingHashManager;
use App\Core\Auth\PasswordPolicy;
use App\Core\License\LicenseGateway;
use App\Rules\SafeUrl;
use App\Services\Core\SeoService;
use App\View\Components\BadgeStateComponant;
use App\View\Components\Provisioning\ServiceDaysRemaining;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    const VERSION = '2.17.2';

    // Laravel waits 30s by default, too long to keep a customer staring at a form
    const BREACH_CHECK_TIMEOUT = 5;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton('license', LicenseGateway::class);
        $this->app->singleton('seo', SeoService::class);
        // extend, not singleton: HashServiceProvider is deferred and would overwrite the binding
        $this->app->extend('hash', fn ($manager, $app) => new MigratingHashManager($app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->definePasswordRules();
        $this->callAfterResolving('validator', fn ($validator) => $validator->extend('page_link', fn (string $attribute, mixed $value) => SafeUrl::isPageLink($value)));

        if ($this->app->environment('production') && config('app.debug')) {
            // si il n'y a pas d'admin connecté, on désactive le debug pour éviter de divulguer des informations sensibles
            if (! auth()->check() || ! auth('admin')->check() || ! auth('admin')->user()) {
                config(['app.debug' => false]);
                // logger()->warning('APP_DEBUG was true in production environment - forced to false at boot. Operator must set APP_DEBUG=false explicitly in .env to silence this.');
            }
        }

        // The arguments of a call may hold what a visitor typed, and end up in the log with the stack trace.
        if (! config('app.debug')) {
            ini_set('zend.exception_ignore_args', '1');
        }

        if (env('APP_FORCE_HTTPS', $this->app->environment('production'))) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        Builder::macro('whereLike', function (string $attribute, string $searchTerm) {
            return $this->orWhere($attribute, 'LIKE', "%{$searchTerm}%");
        });
        Paginator::defaultView('shared.layouts.default-pagination');
        Blade::component('badge-state', BadgeStateComponant::class);
        Blade::component('service-days-remaining', ServiceDaysRemaining::class);
        \View::share('clientxcms_version', self::VERSION);
    }

    // The historical fallback remains length-based; administrators may opt into composition levels.
    private function definePasswordRules(): void
    {
        // Account passwords are bcrypt-bound. Hypervisor passwords use PasswordPolicy::vm().
        Password::defaults(fn () => PasswordPolicy::account());

        // extend, not singleton: ValidationServiceProvider is deferred and would overwrite it
        $this->app->extend(UncompromisedVerifier::class, function ($verifier, $app) {
            return new NotPwnedVerifier($app[HttpFactory::class], self::BREACH_CHECK_TIMEOUT);
        });
    }
}
