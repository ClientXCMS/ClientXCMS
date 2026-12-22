<?php

namespace App\Http\Middleware;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeApplicationApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user();

        // The core routes are for the team, whatever ability they name.
        if (! $admin instanceof Admin) {
            EnsureApplicationApiPrincipal::deny($request, 'not_a_team_member', $admin);
        }

        if (! $admin->isActive() || ! $admin->role) {
            EnsureApplicationApiPrincipal::deny($request, 'not_an_active_admin', $admin);
        }

        // A session principal carries a TransientToken that answers true to every ability, and it exists before the second factor is validated: this API is token only.
        if ($admin->currentAccessToken() instanceof TransientToken) {
            EnsureApplicationApiPrincipal::deny($request, 'session_principal', $admin);
        }

        $name = $request->route()?->getName();
        $parts = explode('.', (string) $name);
        $resource = $parts[2] ?? null;
        $action = $parts[3] ?? null;

        $permissions = self::permissionsFor($resource, $action);

        if ($permissions === [] || ! $admin->role->is_admin && ! $admin->role->hasAnyPermission($permissions)) {
            EnsureApplicationApiPrincipal::deny($request, 'missing_permission', $admin);
        }

        return $next($request);
    }

    /**
     * Role permissions (any of them) needed for an action on an application API resource.
     * An empty array means the resource is unknown and is refused.
     *
     * @return list<string>
     */
    public static function permissionsFor(?string $resource, ?string $action): array
    {
        return match ($resource) {
            'health' => [Permission::ALLOWED],
            'license' => [Permission::MANAGE_LICENSE],
            'customers' => in_array($action, ['index', 'show'], true)
                ? [Permission::SHOW_CUSTOMERS, Permission::MANAGE_CUSTOMERS]
                : [Permission::MANAGE_CUSTOMERS],
            'invoices' => match ($action) {
                'index', 'show', 'pdf', 'download' => [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES],
                'store' => [Permission::CREATE_INVOICES, Permission::MANAGE_INVOICES],
                'export' => [Permission::EXPORT_INVOICES, Permission::MANAGE_INVOICES],
                default => [Permission::MANAGE_INVOICES],
            },
            'services' => in_array($action, ['index', 'show'], true)
                ? [Permission::SHOW_SERVICES, Permission::MANAGE_SERVICES]
                : [Permission::MANAGE_SERVICES],
            'tickets' => match ($action) {
                'index', 'show' => [Permission::MANAGE_TICKETS],
                'close', 'delete' => [Permission::CLOSE_TICKETS],
                'reopen' => [Permission::CLOSE_TICKETS, Permission::MANAGE_TICKETS],
                default => [Permission::MANAGE_TICKETS],
            },
            'departments' => [Permission::MANAGE_DEPARTMENTS],
            'products', 'pricings' => [Permission::MANAGE_PRODUCTS],
            'groups' => [Permission::MANAGE_GROUPS],
            'coupons' => [Permission::MANAGE_COUPONS],
            'servers' => [Permission::MANAGE_SERVERS],
            'logs' => [Permission::SHOW_LOGS],
            'subdomains' => [Permission::MANAGE_SUBDOMAINS_HOSTS],
            'cancellation_reasons' => [Permission::MANAGE_SERVICES],
            default => [],
        };
    }

    /**
     * Whether the token and the role of the admin both allow this action on this
     * resource, as this middleware and the route "ability:" checks require. Used for
     * the resources that a request reaches indirectly (eager-loaded includes).
     */
    public static function allows(Admin $admin, string $resource, string $action): bool
    {
        // tokenCan() also answers true for a "*" token, like the routes' "ability:<res>:<action>,*".
        if (! $admin->tokenCan($resource.':'.$action)) {
            return false;
        }
        $permissions = self::permissionsFor($resource, $action);

        return $permissions !== [] && ($admin->role->is_admin || $admin->role->hasAnyPermission($permissions));
    }
}
