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
use Symfony\Component\HttpFoundation\Response;

class RequireSetupSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        if (is_installed()) {
            return $next($request);
        }
        $unlocked = app('installer')->isSetupUnlocked($request->session());
        if (! $request->is('install/settings')) {
            return $unlocked ? $next($request) : redirect()->to('install/settings');
        }
        // InstallationMiddleware lets this page through at every step so a session can send the code; once unlocked, its current step applies again.
        $step = app(InstallationMiddleware::class)->step();
        if (! $unlocked || $step === 'install/settings') {
            return $next($request);
        }
        $request->session()->reflash();

        return redirect()->to($step);
    }
}
