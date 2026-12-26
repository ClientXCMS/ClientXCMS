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

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Names, once a day, the API routes of an extension that return a credential. The response is left as it is:
 * the extension has not declared apiWithoutCredentials() yet.
 */
class ReportApiCredentials
{
    public const RETURNED = 'extensions.api_route.credentials_returned';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response instanceof JsonResponse && $response->isSuccessful()) {
            $fields = array_values(array_unique(WithoutCredentials::strip($response->getData())));
            sort($fields);
            $context = ['method' => $request->method(), 'route' => $request->route()->uri(), 'fields' => $fields];
            if ($fields !== [] && Cache::add('api-route-credentials:'.sha1(implode(' ', [$context['method'], $context['route'], ...$fields])), true, now()->addDay())) {
                Log::warning(self::RETURNED, $context);
            }
        }

        return $response;
    }
}
