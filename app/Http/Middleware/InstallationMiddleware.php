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

use App\Models\Admin\Admin;
use Closure;
use Illuminate\Http\Request;
use Schema;
use Symfony\Component\HttpFoundation\Response;

class InstallationMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! is_installed()) {
            $isEnvFileIsValid = app('installer')->isEnvFileIsValid();
            if ($isEnvFileIsValid->getStatusCode() != 200) {
                return $isEnvFileIsValid;
            }
            // The settings page stays reachable so a new session can send the setup code; RequireSetupSecret brings an unlocked one back to its step.
            if ($request->is('licensing/return', 'install/settings')) {
                return $next($request);
            }
            $step = $this->step();
            if ($step == \URL::getRequest()->path()) {
                return $next($request);
            }

            return redirect()->to($step);

        }

        return $next($request);
    }

    public function step(): string
    {
        $step = 'install/settings';
        $settingsDone = app('installer')->hasOauthLicence() || setting('app_install_settings_done');
        if ($settingsDone && app('installer')->isMigrated()) {
            $step = 'install/register';
        }

        if (Schema::hasTable('admins')) {
            if (Admin::count() > 0) {
                $step = 'install/summary';
            }
        }

        return $step;
    }
}
