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
