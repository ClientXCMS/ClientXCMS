<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;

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
        $user = $request->user();

        return $user ? $user::class.'|'.$user->getAuthIdentifier() : $request->ip();
    }
}
