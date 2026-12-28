<?php

namespace App\Http\Middleware;

use App\Models\Admin\Admin;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureApplicationApiPrincipal
{
    public function handle(Request $request, Closure $next): Response
    {
        // Only an account resolved by the sanctum guard is checked: a public route, or one that names another guard, keeps what it declares.
        $guard = Auth::guard('sanctum');
        if (! $guard->hasUser()) {
            return $next($request);
        }

        $principal = $guard->user();

        // This API is key only: a session is not an API key.
        $key = $principal->currentAccessToken();
        if (! $key instanceof PersonalAccessToken) {
            self::deny($request, 'session_principal', $principal);
        }

        if ($principal instanceof Admin) {
            if (! $principal->isActive() || ! $principal->role) {
                self::deny($request, 'not_an_active_admin', $principal);
            }
        } elseif ($key->can('*') || ! $this->namesAnAbility($request)) {
            self::deny($request, 'not_a_team_member', $principal);
        }

        $response = $next($request);
        // The ability check runs further down the pipeline, which hands its refusal back as a response.
        if (($response->exception ?? null) instanceof MissingAbilityException) {
            self::logRefusal($request, 'missing_ability', $principal);
        }

        return $response;
    }

    public static function deny(Request $request, string $reason, ?Authenticatable $principal): never
    {
        self::logRefusal($request, $reason, $principal);

        abort(403);
    }

    private static function logRefusal(Request $request, string $reason, ?Authenticatable $principal): void
    {
        $key = $principal?->currentAccessToken();

        Log::warning('Application API request refused', [
            'reason' => $reason,
            'route' => $request->route()?->getName(),
            'method' => $request->method(),
            'ip' => $request->ip(),
            'principal' => $principal ? $principal::class : null,
            'principal_id' => $principal?->getAuthIdentifier(),
            'key_id' => $key instanceof PersonalAccessToken ? $key->getKey() : null,
        ]);
    }

    // An account outside the team is only expected where the route itself names the ability its key must carry.
    private function namesAnAbility(Request $request): bool
    {
        foreach (Route::gatherRouteMiddleware($request->route()) as $middleware) {
            if (is_string($middleware) && in_array(strstr($middleware, ':', true), [CheckAbilities::class, CheckForAnyAbility::class], true)) {
                return true;
            }
        }

        return false;
    }
}
