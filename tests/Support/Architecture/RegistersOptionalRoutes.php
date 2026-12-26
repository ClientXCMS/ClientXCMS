<?php

namespace Tests\Support\Architecture;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

trait RegistersOptionalRoutes
{
    /**
     * Every optional feature is switched on before the routes are registered, so the routes it adds are inspected too.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app) {
            $app['config']->set('features', array_map(fn () => true, $app['config']->get('features', [])));
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
