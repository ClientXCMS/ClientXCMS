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
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermissionIsDeclared
{
    /**
     * Route action key the core sets on its own administration and client API routes: any other route comes from an extension.
     */
    public const CORE = 'core';

    public const WARNING = 'extensions.admin_route.permission_not_declared';

    public function __construct(private Router $router) {}

    /**
     * An extension route of the administration declares its permission, from its provider or with the "permission" middleware.
     * A route without a declaration is refused to a role that is not administrator, and reported once a day.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $staff = $request->user('admin');
        if ($staff !== null && $route->getAction(self::CORE) !== true && $staff->role?->isAdmin() !== true && ! RequirePermission::declaredIn($this->router->gatherRouteMiddleware($route))) {
            $this->report($request, $route);
            abort(403);
        }

        return $next($request);
    }

    private function report(Request $request, Route $route): void
    {
        if (Cache::add('admin-route-without-permission:'.sha1($request->method().' '.$route->uri()), true, now()->addDay())) {
            logger()->warning(self::WARNING, [
                'method' => $request->method(),
                'route' => $route->uri(),
                'action' => $route->getActionName(),
            ]);
        }
    }
}
