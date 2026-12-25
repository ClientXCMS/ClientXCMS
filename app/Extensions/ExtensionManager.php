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

use App\Core\License\LicenseGateway;
use App\DTO\Core\Extensions\ExtensionDTO;
use App\Exceptions\ExtensionException;
use App\Models\Admin\EmailTemplate;
use App\Models\Admin\Setting;
use App\Theme\ThemeManager;
use Composer\Autoload\ClassLoader;
use Composer\Semver\VersionParser;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;

class ExtensionManager extends ExtensionCollectionsManager
{
    private const CATALOG_UNAVAILABLE_KEY = 'extensions_catalog_unavailable';

    private Filesystem $files;

    private array $extensions = [];

    private static ?array $testExtensions = null;

    public function __construct()
    {
        $this->files = new Filesystem;
        parent::__construct();
    }

    public function autoload(Application $app, bool $enabledOnly = true): void
    {
        $composer = $this->files->getRequire(base_path('vendor/autoload.php'));
        $this->autoloadModules($composer, $enabledOnly);
        $this->autoloadAddons($composer, $enabledOnly);
    }

    public static function readExtensionJson(): array
    {
        if (app()->environment('testing')) {
            if (self::$testExtensions === null) {
                self::$testExtensions = [];
            }

            return self::$testExtensions;
        }

        $path = base_path('bootstrap/cache/extensions.json');
        if (! file_exists($path)) {
            self::writeExtensionJson([]);
        }
        $json = json_decode(file_get_contents($path), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new ExtensionException('Unable to read extensions.json file');
        }

        return $json;
    }

    /**
     * @throws \Exception
     */
    public static function writeExtensionJson(array $extensions): void
    {
        if (app()->environment('testing')) {
            self::$testExtensions = $extensions;

            return;
        }

        try {
            $path = base_path('bootstrap/cache');
            if (! file_exists($path)) {
                mkdir($path, 0755, true);
            }
        } catch (\Exception $e) {
            throw new ExtensionException('Unable to create bootstrap/cache directory');
        }
        $path = base_path('bootstrap/cache/extensions.json');
        $edit = file_put_contents($path, json_encode($extensions, JSON_PRETTY_PRINT));
        if (! $edit) {
            throw new ExtensionException('Unable to write extensions.json file');
        }
    }

    public function fetch()
    {
        $cache = new \Illuminate\Cache\CacheManager(app());
        if ($cache->has('extensions_array') && $this->extensions == []) {
            $this->extensions = $cache->get('extensions_array');
        }
        if ($this->extensions !== [] || \Cache::has(self::CATALOG_UNAVAILABLE_KEY)) {
            return $this->extensions;
        }
        try {
            $extensions = self::makeRequest();
        } catch (ExtensionException) {
            // Offline or firewalled installs keep listing what is on disk; retried after a short pause
            // so an unreachable marketplace does not slow every admin page down.
            \Cache::put(self::CATALOG_UNAVAILABLE_KEY, true, now()->addMinutes(10));

            return [];
        }
        $cache->put('extensions_array', $extensions, now()->addDays(7));

        return $extensions;
    }

    public function isCatalogAvailable(): bool
    {
        $this->fetch();

        return ! \Cache::has(self::CATALOG_UNAVAILABLE_KEY);
    }

    public function getGroupsWithExtensions(): array
    {
        $fetch = $this->fetch();
        $groups = $fetch['groups'] ?? [];
        $items = $this->getAllExtensions();
        $return = [];
        foreach ($groups as $group) {
            $return[$group['name']] = ['items' => collect($items)->filter(function (ExtensionDTO $item) use ($group) {
                if (! array_key_exists('group_uuid', $item->api)) {
                    return false;
                }

                return $item->api['group_uuid'] == $group['uuid'];
            }), 'icon' => $group['icon']];
        }
        $return['Un Official'] = ['items' => collect($items)->filter(function (ExtensionDTO $item) {
            return $item->isUnofficial();
        }), 'icon' => 'bi bi-star'];
        foreach ($return as $key => $group) {
            if ($group['items']->isEmpty()) {
                unset($return[$key]);
            }
        }

        return $return;
    }

    private static function makeRequest()
    {
        if (app()->environment('testing')) {
            return [];
        }
        try {
            $response = \Http::timeout(10)->get(LicenseGateway::getDomain().'/api/resources');

            return $response->json('data', []);
        } catch (\Exception $e) {
            throw new ExtensionException($e->getMessage());
        }
    }

    public function getExtension(string $type, string $uuid): ExtensionDTO
    {
        $extensions = $this->getAllExtensions();
        $extension = $extensions->first(function ($item) use ($uuid, $type) {
            return $item->uuid == $uuid && $item->type() == $type;
        });
        if ($extension == null) {
            throw new ExtensionException('Extension not found');
        }

        return $extension;
    }

    public function getAllExtensions(bool $withTheme = true, bool $withUnofficial = true)
    {
        $installed = $this->fetchInstalledExtensions();
        // Keyed by uuid, not two parallel arrays: array_search() returns false
        // on a miss, and PHP casts that false into the array key 0, so
        // $versions[array_search(...)] silently reads a *different*
        // extension's version instead of ever falling through to null.
        $versionsByUuid = collect($installed)->pluck('version', 'uuid');
        $bootErrors = collect($installed)
            ->filter(fn (array $extension) => isset($extension['boot_error']))
            ->mapWithKeys(fn (array $extension) => [($extension['type'] ?? '').'/'.$extension['uuid'] => $extension['boot_error']]);
        $enabled = $this->fetchEnabledExtensions();
        $theme = app('theme')->getTheme();
        $enabled = array_merge($enabled, [$theme->uuid]);
        $versionsByUuid->put($theme->uuid, $theme->version);
        if (setting('email_template_name') != null) {
            $enabled = array_merge($enabled, [\setting('email_template_name')]);
        }
        $return = collect($this->fetch()['items'] ?? [])->filter(function (array $extensionDTO) use ($withTheme) {
            $allowedTypes = array_diff(ExtensionType::singularValues(), $withTheme ? [] : [ExtensionType::Theme->value]);

            return in_array($extensionDTO['type'], $allowedTypes);
        })->map(function ($extension) use ($versionsByUuid, $enabled, $bootErrors) {
            $extension['enabled'] = in_array($extension['uuid'], $enabled);
            $extension['api'] = $extension;
            $bootErrorKey = $extension['type'].'s/'.$extension['uuid'];
            if ($bootErrors->has($bootErrorKey)) {
                $extension['api']['boot_error'] = $bootErrors->get($bootErrorKey);
            }
            $extension['version'] = $versionsByUuid->get($extension['uuid']);

            return ExtensionDTO::fromArray($extension);
        });
        if (! $withUnofficial) {
            return $return;
        }
        $unofficial = collect($this->fetchUnofficialExtensions($return->pluck('uuid')->toArray(), $enabled))
            ->map(function (ExtensionDTO $extension) use ($bootErrors) {
                $bootErrorKey = $extension->type().'/'.$extension->uuid;
                if ($bootErrors->has($bootErrorKey)) {
                    $extension->api['boot_error'] = $bootErrors->get($bootErrorKey);
                }

                return $extension;
            });

        return $return->merge($unofficial);
    }

    public function fetchInstalledExtensions()
    {
        $extensions = self::readExtensionJson();

        return collect($extensions['modules'] ?? [])->merge($extensions['addons'] ?? [])->merge($extensions['themes'] ?? [])->merge($extensions['email_templates'] ?? [])->where('installed', true)->toArray();
    }

    public function extensionIsEnabled(string $uuid): bool
    {
        $extensions = $this->fetchEnabledExtensions();

        return in_array($uuid, $extensions);
    }

    public function extensionIsEnabledForType(string $type, string $uuid): bool
    {
        $extensions = self::readExtensionJson();
        $entry = collect($extensions[$type] ?? [])->first(function ($item) use ($uuid) {
            return $item['uuid'] === $uuid;
        });

        return $entry !== null && ($entry['enabled'] ?? false);
    }

    public function getVersion(string $uuid): ?string
    {
        $extensions = $this->fetchInstalledExtensions();
        $extension = collect($extensions)->first(function ($item) use ($uuid) {
            return $item['uuid'] == $uuid;
        });

        return $extension['version'] ?? null;
    }

    public function fetchEnabledExtensions(): array
    {
        $extensions = self::readExtensionJson();
        $extensions = collect($extensions['modules'] ?? [])->merge($extensions['addons'] ?? [])->merge($extensions['themes'] ?? [])->merge($extensions['email_templates'] ?? [])->where('enabled', true);
        foreach ($extensions as $extension) {
            if (! ExtensionDTO::fromArray($extension)->isActivable()) {
                $extensions = $extensions->filter(function ($item) use ($extension) {
                    return $item['uuid'] != $extension['uuid'];
                });
            }
        }

        return $extensions->pluck('uuid')->toArray();
    }

    public function update(string $type, string $extension)
    {
        $extensions = self::readExtensionJson();
        $api = collect($this->fetch()['items'] ?? [])->first(function ($item) use ($extension) {
            return $item['uuid'] == $extension;
        });
        if ($api == null) {
            throw new ExtensionException('Extension not found in the API');
        }
        $extensions[$type] = self::upsertLocalEntry($extensions[$type] ?? [], $type, $extension, $api);

        try {
            (new UpdaterManager)->update($extension, ExtensionType::fromAny($type));
            self::writeExtensionJson($extensions);
        } catch (\Exception $e) {
            throw new ExtensionException('Error in UpdaterManager: '.$e->getMessage());
        }
        // The files keep the date of the archive, older than the compiled views of the previous version.
        Artisan::call('view:clear');
        ThemeManager::clearCache();
    }

    /**
     * Updates the matching local entry if one exists, otherwise registers a
     * new one - so an extension already present on disk but never installed
     * through the app (cloned in by a dev tool, or left behind by a failed
     * previous install) gets picked up by its first successful update
     * instead of staying unregistered forever, one map() over an entry that
     * was never there to match.
     */
    private static function upsertLocalEntry(array $entries, string $type, string $uuid, array $api): array
    {
        $matched = false;
        $entries = collect($entries)->map(function ($item) use ($uuid, $api, &$matched) {
            if ($item['uuid'] == $uuid) {
                $matched = true;
                $item['version'] = $api['version'];
                $item['api'] = $api;
            }

            return $item;
        });
        if (! $matched) {
            $entries->push([
                'uuid' => $uuid,
                'version' => $api['version'],
                'type' => $type,
                'enabled' => false,
                'installed' => true,
                'api' => $api,
            ]);
        }

        return $entries->values()->toArray();
    }

    public function checkPrerequisitesForEnable(string $type, string $extension): array
    {
        if ($type == 'themes') {
            $file = base_path('resources/themes/'.$extension.'/theme.json');
        } elseif ($type == 'addons' || $type == 'modules') {
            $file = base_path($type.'/'.$extension.'/composer.json');
        } else {
            return [];
        }
        if (! file_exists($file)) {
            throw new ExtensionException(__('extensions.flash.composer_not_found'));
        }
        if ($type == 'themes') {
            return [];
        }
        $composerJson = json_decode((new Filesystem)->get($file), true);

        return $this->checkPrerequisites($composerJson);
    }

    public function enable(string $type, string $extension)
    {
        $extensions = self::readExtensionJson();
        $api = collect($this->fetch()['items'] ?? [])->first(function ($item) use ($extension) {
            return $item['uuid'] == $extension;
        });
        if ($api == null) {
            $AllExtensions = $this->getAllExtensions();
            $api = $AllExtensions->first(function ($item) use ($extension) {
                return $item->uuid == $extension;
            });
            if ($api == null) {
                throw new ExtensionException('Extension not found');
            }
            $api = $api->api;
        }
        if ($type == 'email_templates') {
            Setting::updateSettings(['email_template_name' => $extension]);
        }
        if ($type == 'themes') {
            app('theme')->setTheme($extension, true);
        }
        if (in_array($type, ['email_templates', 'themes'])) {
            $extensions[$type] = collect($extensions[$type] ?? [])->map(function ($item) use ($extension) {
                if ($item['uuid'] != $extension) {
                    $item['enabled'] = false;
                }

                return $item;
            })->toArray();
        }
        if (collect($extensions[$type] ?? [])->where('uuid', $extension)->isEmpty()) {
            $extensions[$type][] = ['uuid' => $extension, 'version' => $api['version'] ?? 'v1.0', 'type' => $type, 'enabled' => true, 'installed' => true, 'api' => $api];
        }
        $extensions[$type] = collect($extensions[$type])->map(function ($item) use ($extension, $api) {
            if ($item['uuid'] == $extension) {
                $item['enabled'] = true;
                $item['api'] = $api;
            }

            return $item;
        })->toArray();
        try {
            self::writeExtensionJson($extensions);
        } catch (\Exception $e) {
            throw new ExtensionException('Unable to write extensions.json file: '.$e->getMessage());
        }
    }

    public function uninstall(string $type, string $extension): void
    {
        $this->validateExtensionIdentifier($extension);

        if ($type == 'email_templates') {
            EmailTemplate::removeTemplate($extension);
        }
        $extensions = self::readExtensionJson();
        $folderPath = $this->getExtensionPath($type, $extension);
        if ($this->files->isDirectory($folderPath)) {
            if (! $this->files->deleteDirectory($folderPath)) {
                throw new ExtensionException('Unable to delete extension directory');
            }
        }
        $extensions[$type] = collect($extensions[$type] ?? [])->filter(function ($item) use ($extension) {
            return $item['uuid'] !== $extension;
        })->values()->toArray();

        self::writeExtensionJson($extensions);
    }

    public function getExtensionPath(string $type, string $extension): string
    {
        $extensionType = ExtensionType::tryFromAny($type);

        return $extensionType?->absolutePath($extension) ?? base_path($type.'/'.$extension);
    }

    private function validateExtensionIdentifier(string $extension): void
    {
        if (! preg_match('/^[a-zA-Z0-9_-]+$/', $extension)) {
            throw new ExtensionException('Invalid extension identifier');
        }
    }

    public function disable(string $type, string $extension)
    {
        $extensions = self::readExtensionJson();
        $extensions[$type] = collect($extensions[$type] ?? [])->map(function ($item) use ($extension) {
            if ($item['uuid'] == $extension) {
                $item['enabled'] = false;
            }

            return $item;
        })->toArray();
        if (in_array($type, ['email_templates', 'themes'])) {
            $extensions[$type] = collect($extensions[$type] ?? [])->map(function ($item) use ($extension) {
                if ($item['uuid'] != $extension) {
                    $item['enabled'] = false;
                }

                return $item;
            })->toArray();
        }
        if ($type == 'email_templates') {
            Setting::updateSettings(['email_template_name' => null]);
        }
        if ($type == 'themes') {
            app('theme')->setTheme('default', true);
        }
        try {
            self::writeExtensionJson($extensions);
        } catch (\Exception $e) {
        }
        if ($type == 'themes') {
            ThemeManager::clearCache();
        }
    }

    public function checkPrerequisites(array $composerJson): array
    {
        $errors = [];
        $parser = new VersionParser;
        $prerequisites = $composerJson['prerequisites'] ?? [];
        foreach ($prerequisites as $prerequisite => $version) {
            if ($version == 'loaded') {
                if (! extension_loaded($prerequisite)) {
                    $errors[] = __('extensions.flash.extension_not_loaded', ['extension' => $prerequisite]);
                }
            } else {
                $currentVersion = $this->getVersion($prerequisite);
                if ($currentVersion == null || ! $this->extensionIsEnabled($prerequisite)) {
                    $errors[] = __('extensions.flash.extension_not_enabled', ['extension' => $prerequisite]);

                    continue;
                }
                $min = $parser->parseConstraints($version);
                $current = $parser->parseConstraints($currentVersion);
                if (! $min->matches($current)) {
                    $errors[] = __('extensions.flash.extension_version_not_compatible', ['extension' => $prerequisite, 'version' => $version, 'current' => $currentVersion]);
                }
            }
        }

        return $errors;
    }

    private function autoloadModules(ClassLoader $composer, bool $enabledOnly = true)
    {
        $modules = app('module')->getExtensions($enabledOnly);
        foreach ($modules as $module) {
            ExtensionSandbox::autoload(app('module'), $module, app(), $composer);
        }
    }

    private function autoloadAddons(ClassLoader $composer, bool $enabledOnly = true)
    {
        $addons = app('addon')->getExtensions($enabledOnly);
        foreach ($addons as $addon) {
            ExtensionSandbox::autoload(app('addon'), $addon, app(), $composer);
        }
    }

    private function fetchUnofficialExtensions(array $extensions, array $enabled)
    {
        $unofficial = [];
        foreach ([ExtensionType::Module, ExtensionType::Theme, ExtensionType::Addon] as $type) {
            $unofficial = array_merge($unofficial, $this->scanFolder($type->directory(), $type->value, $extensions, $enabled));
        }

        return $unofficial;
    }

    private function scanFolder(string $folder, string $type, array $extensions, array $enabled)
    {
        $scan = $this->files->directories(base_path($folder));
        $unofficial = [];
        foreach ($scan as $extension) {
            $pathinfo = pathinfo($extension);
            if (in_array($pathinfo['basename'], $extensions)) {
                continue;
            }
            $extensionFile = $extension.'/'.$type.'.json';
            if (! file_exists($extensionFile)) {
                continue;
            }
            $extension = json_decode(file_get_contents($extensionFile), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                continue;
            }
            $unofficial[] = ExtensionDTO::fromArray([
                'uuid' => $extension['uuid'],
                'version' => $extension['version'] ?? '1.0.0',
                'type' => $type,
                'installed' => true,
                'enabled' => in_array($extension['uuid'], $enabled),
                'api' => [
                    'name' => $extension['name'],
                    'description' => $extension['description'] ?? null,
                    'unofficial' => true,
                    'prices' => $extension['prices'] ?? [],
                    'thumbnail' => $extension['thumbnail'] ?? null,
                    'author' => $extension['author'] ?? ['name' => 'Unknown'],
                    'providers' => collect($extension['providers'] ?? [])->map(function ($provider) {
                        return [
                            'provider' => $provider,
                        ];
                    })->toArray(),
                ],
            ]);
        }

        return $unofficial;
    }
}
