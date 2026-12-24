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

use App\Models\Account\CustomerAccountAccess;
use App\Models\Account\CustomerAccountInvitation;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Provisioning\Service;
use App\Policies\CustomerAccountAccessPolicy;
use App\Policies\CustomerAccountInvitationPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\ServicePolicy;
use App\Policies\SupportMessagePolicy;
use App\Policies\SupportTicketPolicy;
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
        CustomerAccountAccess::class => CustomerAccountAccessPolicy::class,
        CustomerAccountInvitation::class => CustomerAccountInvitationPolicy::class,
        Invoice::class => InvoicePolicy::class,
        Service::class => ServicePolicy::class,
        SupportMessage::class => SupportMessagePolicy::class,
        SupportTicket::class => SupportTicketPolicy::class,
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
        // The end written on a key decides. Without one, the configured limit applies to a customer key and a team key has no end.
        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $token, bool $isValid) => $isValid
            || ($token->expires_at?->isFuture() ?? $token->tokenable instanceof Admin));
    }
}
