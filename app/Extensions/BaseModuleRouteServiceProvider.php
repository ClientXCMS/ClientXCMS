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

namespace App\Extensions;

use Illuminate\Support\ServiceProvider;

abstract class BaseModuleRouteServiceProvider extends ServiceProvider
{
    /**
     * Define the routes for the plugin.
     */
    abstract public function loadRoutes();

    /**
     * Bootstrap any plugin services.
     */
    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            $this->loadRoutes();
        }
    }
}
