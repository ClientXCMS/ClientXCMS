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
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RequirePermission
{
    /**
     * Refuses a staff member who does not hold every permission the route declares.
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        abort_if($permissions === [], 403);
        foreach ($permissions as $permission) {
            staff_aborts_permission($permission);
        }

        return $next($request);
    }

    /**
     * @param  array<int, mixed>  $middleware  resolved middleware of a route
     */
    public static function declaredIn(array $middleware): bool
    {
        foreach ($middleware as $name) {
            if (is_string($name) && Str::before($name, ':') === self::class) {
                return true;
            }
        }

        return false;
    }
}
