<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;
use Laravel\Sanctum\PersonalAccessToken;

class ThrottleRequests extends BaseThrottleRequests
{
    // Unnamed limits count per route and per account type: one route never spends another's budget, a customer never a staff member's.
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        if ($route === null) {
            return parent::resolveRequestSignature($request);
        }

        $signature = implode('|', [$route->getDomain(), implode(',', $route->methods()), $route->uri(), static::requester($request)]);

        return self::$shouldHashKeys ? sha1($signature) : $signature;
    }

    public static function requester(Request $request): string
    {
        // The admin middleware does not change the default guard, which may hold the customer that staff are signed in as.
        $user = self::isAdminRoute($request) ? $request->user('admin') : $request->user();

        return $user ? $user::class.'|'.$user->getAuthIdentifier() : $request->ip();
    }

    public static function apiKey(Request $request): string
    {
        $key = $request->user()?->currentAccessToken();

        return $key instanceof PersonalAccessToken ? 'key|'.$key->getKey() : static::requester($request);
    }

    private static function isAdminRoute(Request $request): bool
    {
        return array_intersect(['admin', isAdminMiddleware::class], array_filter($request->route()?->gatherMiddleware() ?? [], 'is_string')) !== [];
    }
}
