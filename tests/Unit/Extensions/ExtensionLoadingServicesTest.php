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

namespace Tests\Unit\Extensions;

use App\Extensions\ExtensionManager;
use App\Providers\ExtensionServiceProvider;
use Illuminate\Cache\CacheManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Illuminate\Redis\RedisManager;
use Tests\TestCase;

class ExtensionLoadingServicesTest extends TestCase
{
    public function test_extensions_can_use_the_cache_while_they_are_registered(): void
    {
        $current = app();
        $extensions = new class extends ExtensionManager
        {
            public array $services = [];

            public function autoload(ApplicationContract $app, bool $enabledOnly = true): void
            {
                $this->services = [$app->make('cache')::class, $app->make('redis')::class];
            }
        };

        try {
            $starting = new Application(base_path());
            $starting->instance('config', $current['config']);
            $starting->instance('settings', $current['settings']);
            $starting->instance(ExtensionManager::class, $extensions);
            (new ExtensionServiceProvider($starting))->register();
        } finally {
            Container::setInstance($current);
        }

        $this->assertSame([CacheManager::class, RedisManager::class], $extensions->services);
    }
}
