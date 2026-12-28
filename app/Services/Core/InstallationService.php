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

namespace App\Services\Core;

use App\DTO\Install\Prerequisites;
use App\Helpers\EnvEditor;
use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

class InstallationService
{
    private const SETUP_SECRET_FILE = 'setup-secret';

    private const SETUP_SESSION_KEY = 'install_setup_unlocked';

    public function isEnvWritable(): bool
    {
        return is_writable(base_path('.env'));
    }

    public function isEnvExists(): bool
    {
        return file_exists(base_path('.env'));
    }

    public function isStorageWritable(): bool
    {
        return is_writable(storage_path());
    }

    public function getUnwritableDirectories(): array
    {
        $directories = [
            'storage' => storage_path(),
            'bootstrap/cache' => base_path('bootstrap/cache'),
            'modules' => base_path('modules'),
            'addons' => base_path('addons'),
            'resources/themes' => resource_path('themes'),
            'resources/views/vendor/notifications' => resource_path('views/vendor/notifications'),
        ];

        $unwritable = [];
        foreach ($directories as $name => $path) {
            if (is_dir($path) && ! is_writable($path)) {
                $unwritable[] = $name;
            }
        }

        return $unwritable;
    }

    public function canInstalled(): bool
    {
        return $this->isEnvExists() && $this->isEnvWritable();
    }

    public function isEnvFileIsValid(): Response
    {
        if (! $this->isEnvExists()) {
            return new Response('Please create .env file and configure database connection.', 500);
        }
        if (! $this->isEnvWritable()) {
            return new Response('Please make .env file writable.', 500);
        }
        if (! $this->tryConnectDatabase()) {
            return new Response('Please check database connection.', 500);
        }
        $unwritable = $this->getUnwritableDirectories();
        if (! empty($unwritable)) {
            return new Response('Please make the following folders writable: '.implode(', ', $unwritable), 500);
        }
        if (! $this->hasAppKey()) {
            return new Response('Please generate app key with "php artisan key:generate" command on your CLIENTXCMS folder', 500);
        }
        $prerequisites = new Prerequisites;
        if (! empty($prerequisites->errors)) {
            return new Response('Prerequisites : '.implode('<br>', $prerequisites->errors), 500);
        }

        return new Response;
    }

    public function tryConnectDatabase(): bool
    {
        try {
            app()->make('db')->getPdo();

            return true;
        } catch (\Exception $e) {
            if (env('APP_DEBUG')) {
                throw $e;
            }

            return false;
        }
    }

    public function isMigrated(): bool
    {
        return app()->make('db')->getSchemaBuilder()->hasTable('services');
    }

    public function hasOauthLicence()
    {
        if (setting('app_license_refresh_token') == null) {
            return false;
        }
        if ($this->isEnvExists() && $this->isEnvWritable()) {
            return runtime_env('OAUTH_CLIENT_ID') && runtime_env('OAUTH_CLIENT_SECRET');
        }

        return false;
    }

    public function hasAppKey(): bool
    {
        return env('APP_KEY');
    }

    public function updateEnv(array $params)
    {
        EnvEditor::updateEnv($params);
    }

    // Shown only on the server, so whoever completes the web installer proves they can read its files.
    public function setupSecret(): string
    {
        $path = storage_path(self::SETUP_SECRET_FILE);
        // Exclusive creation: concurrent first requests keep a single code.
        $handle = file_exists($path) ? false : @fopen($path, 'x');
        if ($handle !== false) {
            fwrite($handle, bin2hex(random_bytes(16)));
            fclose($handle);
        }

        return trim((string) @file_get_contents($path));
    }

    public function unlockSetup(Session $session, string $secret): bool
    {
        $expected = $this->setupSecret();
        if ($expected === '' || ! hash_equals($expected, trim($secret))) {
            return false;
        }
        $session->migrate(true);
        $session->put(self::SETUP_SESSION_KEY, hash('sha256', $expected));

        return true;
    }

    public function isSetupUnlocked(Session $session): bool
    {
        $bound = $session->get(self::SETUP_SESSION_KEY);
        $expected = $this->setupSecret();

        return is_string($bound) && $expected !== '' && hash_equals(hash('sha256', $expected), $bound);
    }

    public function createInstalledFile(): void
    {
        file_put_contents(storage_path('installed'), 'version='.AppServiceProvider::VERSION.';time='.time());
        File::delete(storage_path(self::SETUP_SECRET_FILE));
    }
}
