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

namespace App\Http;

use App\Http\Middleware\ApiJsonMiddleware;
use App\Http\Middleware\AuthorizeApplicationApi;
use App\Http\Middleware\AuthorizeClientApi;
use App\Http\Middleware\BannedMiddleware;
use App\Http\Middleware\EnsureApplicationApiPrincipal;
use App\Http\Middleware\EnsureClientApiPrincipal;
use App\Http\Middleware\ForceLoginMiddleware;
use App\Http\Middleware\InstallationMiddleware;
use App\Http\Middleware\isAdminMiddleware;
use App\Http\Middleware\LicenseMiddleware;
use App\Http\Middleware\LocaleMiddleware;
use App\Http\Middleware\MaintenanceMiddleware;
use App\Http\Middleware\RecaptchaMiddleware;
use App\Http\Middleware\ThrottleRequests;
use App\Http\Middleware\TrustProxiesMiddleware;
use App\Http\Middleware\Validate2FAMiddleware;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;

class Kernel extends HttpKernel
{
    public function __construct(Application $app, Router $router)
    {
        parent::__construct($app, $router);

        // Account checks run after the rate limit and before model binding.
        $this->addToMiddlewarePriorityBefore(SubstituteBindings::class, EnsureApplicationApiPrincipal::class);
        $this->addToMiddlewarePriorityBefore(SubstituteBindings::class, AuthorizeApplicationApi::class);
        $this->addToMiddlewarePriorityBefore(SubstituteBindings::class, EnsureClientApiPrincipal::class);
        $this->addToMiddlewarePriorityBefore(SubstituteBindings::class, AuthorizeClientApi::class);
    }

    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\UseApplicationUrl::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        InstallationMiddleware::class,
        \App\Http\Middleware\SetSecurityHeaders::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            TrustProxiesMiddleware::class,
            \App\Http\Middleware\RememberSignedInDevice::class,
            \App\Http\Middleware\AuthenticateGuardSessions::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \App\Http\Middleware\RequireSetupSecret::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            LicenseMiddleware::class,
            MaintenanceMiddleware::class,
            ForceLoginMiddleware::class,
            Validate2FAMiddleware::class,
            BannedMiddleware::class,
            LocaleMiddleware::class,
            RecaptchaMiddleware::class,
        ],
        'api' => [
            // Must stay first: a disabled API scope stops here, before any other middleware runs.
            \App\Http\Middleware\EnsureApiEnabled::class,
            TrustProxiesMiddleware::class,
            \App\Http\Middleware\LimitFailedAuthentications::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\AuthenticateGuardSessions::class,
            \App\Http\Middleware\KeyBeforeSession::class,
            ApiJsonMiddleware::class,
            ThrottleRequests::class.':api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            MaintenanceMiddleware::class.':api',
            Validate2FAMiddleware::class,
        ],
        'admin' => [
            IsAdminMiddleware::class,
            \App\Http\Middleware\EnsurePermissionIsDeclared::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used instead of class names to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'admin' => \App\Http\Middleware\isAdminMiddleware::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'password.confirm.admin' => \App\Http\Middleware\RequireAdminPassword::class,
        'permission' => \App\Http\Middleware\RequirePermission::class,
        'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'untrusted.html' => \App\Http\Middleware\IsolateUntrustedHtml::class,
        'throttle' => ThrottleRequests::class,
        'verified' => \App\Http\Middleware\EnsureEmailIsVerified::class,
        'abilities' => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class,
        'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class,
        'csrf' => \App\Http\Middleware\VerifyCsrfToken::class,
    ];
}
