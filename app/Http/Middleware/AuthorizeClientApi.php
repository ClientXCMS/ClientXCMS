<?php

namespace App\Http\Middleware;

use App\Models\Account\Customer;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeClientApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $customer = $request->user();
        $reason = EnsureClientApiPrincipal::refusalReason($request, $customer);

        // A session principal carries a TransientToken that answers true to every ability, and it exists before the second factor is validated: this API is token only.
        if ($customer instanceof Customer && $customer->currentAccessToken() instanceof TransientToken) {
            if ($request->routeIs('api.client.auth.2fa.*')) {
                EnsureClientApiPrincipal::logRefusal($request, 'session_principal', $customer);

                return response()->json(['error' => __('auth.unauthenticated')], 401);
            }

            $reason = 'session_principal';
        }

        if ($reason !== null) {
            EnsureClientApiPrincipal::deny($request, $reason, $customer);
        }

        return $next($request);
    }
}
