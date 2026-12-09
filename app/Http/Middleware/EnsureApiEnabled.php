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

use App\Services\Core\ApiAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of the "api" group: a disabled scope answers before the
 * session, throttling or authentication even start. A plain 404 does not
 * reveal that the endpoint exists.
 */
class EnsureApiEnabled
{
    public function __construct(private readonly ApiAccessService $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $scope = $this->access->scopeForPath($request->decodedPath());
        if ($scope !== null && ! $this->access->isEnabled($scope)) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        return $next($request);
    }
}
