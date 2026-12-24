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

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        // 'App\Models\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();
        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            return config('app.frontend_url')."/password-reset/$token?email={$notifiable->getEmailForPasswordReset()}";
        });
        // The configured limit is for the keys of customers: a team key follows the end chosen for it, and has none without one.
        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $token, bool $isValid) => $isValid
            || ($token->tokenable instanceof Admin && ($token->expires_at === null || $token->expires_at->isFuture())));
        PersonalAccessToken::creating(function (PersonalAccessToken $token) {
            $minutes = (int) config('sanctum.expiration');
            if ($minutes <= 0 || $token->tokenable_type !== (new Customer)->getMorphClass()) {
                return;
            }
            $limit = now()->addMinutes($minutes);
            // Written on the key so that its page and the daily purge read the same end.
            if ($token->expires_at === null || $token->expires_at->isAfter($limit)) {
                $token->expires_at = $limit;
            }
        });
    }
}
