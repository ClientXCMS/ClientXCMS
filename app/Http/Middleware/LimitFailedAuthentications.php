<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2026
 */

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authentication runs before the "api" limit, which therefore never sees a request that fails it.
 * Such a request is counted here, by address, once its outcome is known: a valid key is never held back.
 */
class LimitFailedAuthentications
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! ($response->exception ?? null) instanceof AuthenticationException) {
            return $response;
        }

        return app(ThrottleRequests::class)->handle($request, fn () => $response, 'api-authentication');
    }
}
