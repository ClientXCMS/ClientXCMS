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
