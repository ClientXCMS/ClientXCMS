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

use Auth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class isAdminMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('admin')->check()) {
            return $request->expectsJson()
                ? abort(401, 'Unauthorized')
                : redirect()->guest(route('admin.login'));
        }
        if (! Auth::guard('admin')->user()->isActive()) {
            Auth::guard('admin')->logout();
            \Session::flash('error', 'Your account is not active');

            return $request->expectsJson()
                ? abort(401, 'Unauthorized')
                : redirect()->guest(route('admin.login'));
        }

        return $next($request);
    }
}
