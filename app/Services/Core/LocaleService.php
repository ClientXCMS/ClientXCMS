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

use App\Models\Admin\Setting;
use App\Rules\MaxBytes;
use App\Rules\SafeUrl;
use App\Services\Content\SafeHtml;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

class LocaleService
{
    /**
     * Settings whose translation is rendered without escaping by the themes
     * (the same ones SettingsPersonalizationController::storeBottomMenu cleans).
     */
    const RAW_HTML_SETTINGS = ['theme_footer_description', 'theme_footer_topheberg'];

    /**
     * Raw file hosting, not the REST API: the latter caps unauthenticated
     * callers at 60 requests per hour and per IP, which a shared host burns
     * through on its own, and it wraps every file in base64.
     */
    const DOWNLOAD_HOST = 'https://raw.githubusercontent.com/ClientXCMS/ctx-translations/';

    const DOWNLOAD_DEFAULT_BRANCH = 'main';

    const DOWNLOAD_TIMEOUT = 15;

    const DEFAULT_ENABLED_LOCALES = '["en_GB"]';

    public static ?string $currentLocale = null;

    public static function getLocalesNames(bool $onlyEnabled = true, bool $removeDefault = false)
    {
        return collect(self::getLocales($onlyEnabled, $removeDefault))->mapWithKeys(function ($locale, $key) {
            return [$key => $locale['name']];
        })->toArray();
    }

    public static function fetchCurrentLocale(): string
    {
        if (self::$currentLocale) {
            return self::$currentLocale;
        }
        $locales = array_keys(self::getLocalesNames());
        if (auth('web')->check()) {
            $locale = auth('web')->user()->locale;
            if (in_array($locale, $locales)) {
                return $locale;
            }
        }
        if (auth('admin')->check()) {
            $locale = auth('admin')->user()->locale;
            if (in_array($locale, $locales)) {
                return $locale;
            }
        }
        $cookie = Cookie::get('locale');
        if (in_array($cookie, $locales)) {
            return $cookie;
        }

        return setting('app_default_locale', 'en_GB');
    }

    public static function getLocales(bool $onlyEnabled = true, bool $removeDefault = false)
    {
        $locales = self::getLocalesFromAPI();
        if ($onlyEnabled) {
            $locales = collect($locales)->filter(function ($locale) {
                return $locale['is_enabled'] && $locale['is_downloaded'];
            });
        }
        if ($removeDefault) {
            $locales = collect($locales)->filter(function ($locale) {
                return ! $locale['is_default'];
            });
        }

        return $locales->toArray();
    }

    /**
     * Set the locale in the application
     *
     * @return void
     */
    public static function setLocale(string $locale)
    {
        if (str_contains($locale, '_')) {
            [$locale, $country] = explode('_', $locale);
            self::$currentLocale = $locale.'_'.strtoupper($country);
        }
        app()->setLocale($locale);
    }

    /**
     * Persist the locale in the database and in a cookie
     */
    public static function saveLocale(string $locale): \Illuminate\Http\RedirectResponse
    {
        if (auth('web')->check()) {
            auth('web')->user()->update(['locale' => $locale]);
        }
        if (auth('admin')->check()) {
            auth('admin')->user()->update(['locale' => $locale]);
        }
        Cookie::queue('locale', $locale, 60 * 24 * 365, null, null, false, false);

        return redirect()->back();
    }

    /**
     * Prefers the ctx-translations branch matching this instance's own
     * version. ctx-translations regenerates the per-module structure on its
     * default branch too (not only the legacy single-file format kept there
     * for pre-2.17 instances), so falling back to it when the version branch
     * doesn't exist yet is safe: a key too new to be on the default branch
     * simply renders as its raw key until the version branch is created or
     * merged there, rather than failing the whole download.
     */
    public static function downloadBranch(): string
    {
        return Cache::remember('ctx_translations_branch', now()->addHour(), function () {
            $versionBranch = 'v'.ctx_version();
            $probe = \Http::timeout(self::DOWNLOAD_TIMEOUT)->get(self::DOWNLOAD_HOST."{$versionBranch}/locales.json");

            return $probe->successful() ? $versionBranch : self::DOWNLOAD_DEFAULT_BRANCH;
        });
    }

    /**
     * Every module ctx-translations should have for a locale: fr is always
     * present locally and defines the reference set, so a locale is
     * downloaded module by module against that list, never against
     * whatever the target locale happens to already have on disk.
     */
    protected static function referenceModules(): array
    {
        return collect(File::files(lang_path('fr')))
            ->filter(fn ($file) => $file->getExtension() === 'php')
            ->map(fn ($file) => $file->getFilenameWithoutExtension())
            ->values()
            ->all();
    }

    public static function downloadFiles(string $locale)
    {
        $locales = collect(self::getLocales(false))->keys()->toArray();
        if (! in_array($locale, $locales)) {
            throw new \Exception('The locale file could not be downloaded. The locale is not available.');
        }
        [$locale, $country] = explode('_', $locale);

        $branch = self::downloadBranch();
        $tempDirectory = storage_path($locale);
        File::ensureDirectoryExists($tempDirectory);

        foreach (self::referenceModules() as $module) {
            $http = \Http::timeout(self::DOWNLOAD_TIMEOUT)
                ->get(self::DOWNLOAD_HOST."{$branch}/translations/{$locale}/{$module}.json");
            if ($http->status() !== 200) {
                File::deleteDirectory($tempDirectory);
                throw new \Exception("The locale file could not be downloaded from {$branch}. Status code: {$http->status()}");
            }
            if (! self::isTranslationPayload($http->body())) {
                File::deleteDirectory($tempDirectory);
                throw new \Exception('The locale file could not be downloaded. The server did not return a translation file.');
            }
            File::put("{$tempDirectory}/{$module}.json", $http->body());
        }

        \Artisan::call('translations:import-file', ['--path' => $locale, '--locale' => $locale, '--prune' => true]);
        File::deleteDirectory($tempDirectory);
        \Cache::forget('locales');

        return back();
    }

    public static function getLocalesFromAPI()
    {
        return Cache::rememberForever('locales', function () {
            try {
                $http = \Http::timeout(self::DOWNLOAD_TIMEOUT)->get(self::DOWNLOAD_HOST.self::downloadBranch().'/locales.json');
                $content = $http->status() === 200 && self::isTranslationPayload($http->body())
                    ? json_decode($http->body(), true)
                    : json_decode(self::getLocalesFromLocal(), true);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $content = json_decode(self::getLocalesFromLocal(), true);
            }

            return collect($content)->mapWithKeys(function ($locale, $key) {
                return [$key => [
                    'key' => $locale['key'],
                    'name' => $locale['name'],
                    'flag' => $locale['flag'],
                    'last_check' => Carbon::now()->format('Y-m-d H:i:s'),
                    'is_downloaded' => self::isLocaleDownloaded($locale['key']),
                    'is_default' => self::isLocaleDefault($key),
                    'is_enabled' => self::isLocaleEnabled($key),
                ]];
            });
        });
    }

    public static function toggleLocale(string $key)
    {
        $enabled = json_decode(setting('app_enabled_locales', self::DEFAULT_ENABLED_LOCALES), true);
        if (in_array($key, $enabled)) {
            $enabled = array_diff($enabled, [$key]);
        } else {
            $enabled[] = $key;
        }
        Setting::updateSettings(['app_enabled_locales' => json_encode($enabled)]);
        \Cache::forget('locales');
    }

    private static function isLocaleDownloaded(string $key): bool
    {
        return file_exists(lang_path($key));
    }

    private static function isLocaleDefault(string $key): bool
    {
        return setting('app_default_locale') === $key;
    }

    private static function isLocaleEnabled(string $key): bool
    {
        $enabled = json_decode(setting('app_enabled_locales', self::DEFAULT_ENABLED_LOCALES), true);

        return in_array($key, $enabled) || self::isLocaleDefault($key);
    }

    public static function storeTranslations(string $model, int $model_id, array $translations)
    {
        $item = $model::find($model_id);
        abort_if($item === null, 404);
        $keys = $item->translatableKeys();
        // Translated link targets (menu links) are printed into an href like the base value:
        // refuse unsafe schemes before anything is written.
        foreach ($translations as $locale => $values) {
            foreach ((array) $values as $key => $value) {
                // The database finds a row whatever the letter case of the key: only the declared spelling is accepted, or the checks below would not apply to it.
                if (! array_key_exists($key, $keys)) {
                    throw ValidationException::withMessages([
                        "translations.{$locale}.{$key}" => __('validation.in', ['attribute' => $key]),
                    ]);
                }
                if ($key === 'url' && $value !== null && (! is_string($value) || ! SafeUrl::isSafe($value))) {
                    throw ValidationException::withMessages([
                        "translations.{$locale}.{$key}" => __('validation.url', ['attribute' => $key]),
                    ]);
                }
            }
        }
        DB::transaction(fn () => collect($translations)->map(function ($array, $locale) use ($item, $keys) {
            $translations = collect($array)->filter(function ($key, $array) {
                return $key != null;
            })->toArray();
            foreach ($translations as $key => $value) {
                // "editor" fields are rendered as HTML, like the base value they override:
                // clean them the same way the model's own form does.
                if (($keys[$key] ?? null) === 'editor') {
                    $value = app(SafeHtml::class)->sanitize($value);
                }
                self::refuseOversized($locale, $key, $value);
                $item->saveTranslation($key, $locale, $value);
            }
        }));
    }

    private static function refuseOversized(string $locale, string $key, string $value): void
    {
        if (strlen($value) > MaxBytes::TEXT_COLUMN) {
            throw ValidationException::withMessages([
                "translations.{$locale}.{$key}" => __('validation.max_bytes', ['attribute' => $key, 'max' => MaxBytes::TEXT_COLUMN]),
            ]);
        }
    }

    public static function storeSettingsTranslations(array $translations)
    {
        $settings = new Setting;
        DB::transaction(function () use ($translations, $settings) {
            foreach ($translations as $locale => $values) {
                foreach ($values as $key => $value) {
                    if ($value == null) {
                        continue;
                    }
                    $model = Setting::where('name', $key)->first();
                    if (! $model) {
                        continue;
                    }
                    // The database ignores the letter case, the list of settings to clean does not.
                    if ($model->name !== $key) {
                        continue;
                    }
                    if (in_array($key, self::RAW_HTML_SETTINGS, true)) {
                        $value = app(SafeHtml::class)->sanitize($value);
                    }
                    self::refuseOversized($locale, $key, $value);
                    $settings->id = $model->id;
                    $settings->saveTranslation($key, $locale, $value);
                    \Cache::forget('translations_setting_'.$key);
                }
            }
        });
    }

    private static function getLocalesFromLocal()
    {
        return file_get_contents(resource_path('locales.json'));
    }

    /**
     * A proxy or an error page answering 200 with HTML would otherwise be
     * written to disk and only fail later, during the import.
     */
    private static function isTranslationPayload(string $body): bool
    {
        return json_decode($body, true) !== null && json_last_error() === JSON_ERROR_NONE;
    }

    public static function isValideLocale(string $locale)
    {
        return in_array($locale, array_keys(self::getLocalesNames()));
    }
}
