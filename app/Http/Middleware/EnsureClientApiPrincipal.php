<?php

namespace App\Http\Middleware;

use App\Models\Account\Customer;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureClientApiPrincipal
{
    public const SESSION_WARNING = 'extensions.client_api.session_used';

    public function handle(Request $request, Closure $next): Response
    {
        // Only an account resolved by the sanctum guard is checked: a public route, or one that names another guard, keeps what it declares.
        $guard = Auth::guard('sanctum');
        // The core routes declare AuthorizeClientApi themselves.
        if (! $guard->hasUser() || $request->route()->getAction(EnsurePermissionIsDeclared::CORE) === true) {
            return $next($request);
        }

        $principal = $guard->user();
        $reason = self::refusalReason($request, $principal);
        if ($reason !== null) {
            self::deny($request, $reason, $principal);
        }

        if ($principal->currentAccessToken() instanceof TransientToken) {
            $this->reportSession($request);
        }

        return $next($request);
    }

    /**
     * Why this account may not call the client API, or null when it may: the one rule of the core and extension routes.
     */
    public static function refusalReason(Request $request, ?Authenticatable $principal): ?string
    {
        return match (true) {
            ! $principal instanceof Customer => 'not_a_customer',
            $principal->isBanned() => 'banned',
            $principal->isSuspended() && ! BannedMiddleware::allowsSuspendedAccess($request->route()?->getName()) => 'suspended',
            default => null,
        };
    }

    public static function deny(Request $request, string $reason, ?Authenticatable $principal): never
    {
        self::logRefusal($request, $reason, $principal);

        abort(403);
    }

    public static function logRefusal(Request $request, string $reason, ?Authenticatable $principal): void
    {
        Log::warning('Client API request refused', [
            'reason' => $reason,
            'route' => $request->route()?->getName(),
            'method' => $request->method(),
            'ip' => $request->ip(),
            'principal' => $principal ? $principal::class : null,
            'principal_id' => $principal?->getAuthIdentifier(),
        ]);
    }

    // The client API is key only: an extension route still accepts a customer session, reported once a day.
    private function reportSession(Request $request): void
    {
        $route = $request->route();
        if (Cache::add('client-api-session:'.sha1($request->method().' '.$route->uri()), true, now()->addDay())) {
            Log::warning(self::SESSION_WARNING, [
                'method' => $request->method(),
                'route' => $route->uri(),
                'action' => $route->getActionName(),
            ]);
        }
    }
}
