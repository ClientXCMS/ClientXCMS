<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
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
     * Refuses a staff member who does not hold every permission the route declares; "a|b" asks for one of the two.
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        abort_if($permissions === [], 403);
        foreach ($permissions as $permission) {
            abort_unless(collect(explode('|', $permission))->contains(fn (string $name) => staff_has_permission($name)), 403);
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
