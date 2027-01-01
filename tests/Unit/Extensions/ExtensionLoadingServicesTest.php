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
