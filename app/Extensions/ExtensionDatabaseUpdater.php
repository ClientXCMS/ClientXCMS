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

namespace App\Extensions;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class ExtensionDatabaseUpdater
{
    /**
     * A disabled extension gets its migrations when it is enabled.
     */
    public function isNeededAfterUpdate(string $type, string $extension): bool
    {
        return $type !== 'themes' && app('extension')->extensionIsEnabledForType($type, $extension);
    }

    /**
     * @return \Throwable|null the failure, already reported
     */
    public function tryMigrations(string $type, string $extension): ?\Throwable
    {
        if ($type === 'themes') {
            return null;
        }

        return $this->attempt(
            fn () => Artisan::call('migrate', ['--force' => true, '--path' => $type.'/'.$extension.'/database/migrations']),
            ['extension' => $extension, 'type' => $type, 'step' => 'migrations']
        );
    }

    /**
     * @return \Throwable|null the failure, already reported
     */
    public function trySeeder(): ?\Throwable
    {
        return $this->attempt($this->clearCachesAndSeed(...), ['step' => 'seeder']);
    }

    public function clearCachesAndSeed(): void
    {
        Artisan::call('cache:clear');
        Artisan::call('view:clear');
        Artisan::call('config:clear');
        Artisan::call('db:seed', ['--force' => true]);
    }

    private function attempt(\Closure $step, array $context): ?\Throwable
    {
        try {
            $step();
        } catch (\Throwable $e) {
            Log::error('Extension database update failed', $context);
            report($e);

            return $e;
        }

        return null;
    }
}
