<?php

namespace App\Http\Middleware;

use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/**
 * A request that carries a key belongs to the account of that key: the browser session takes no part in it,
 * so permissions, history and limits all follow the same account. Without a key, Sanctum decides as usual.
 */
class KeyBeforeSession extends EnsureFrontendRequestsAreStateful
{
    public function handle($request, $next)
    {
        if (blank($request->bearerToken())) {
            return parent::handle($request, $next);
        }

        $request->cookies->replace();
        $response = $next($request);
        // The empty session of this request must not replace the one of the browser.
        $response->headers->removeCookie(config('session.cookie'), config('session.path'), config('session.domain'));

        return $response;
    }
}
