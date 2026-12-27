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

use App\Models\Admin\Admin;
use App\Services\Core\LocaleService;
use App\Services\SettingsService;
use App\Services\Store\CurrencyService;

if (! function_exists('setting')) {
    function setting(?string $name = null, mixed $default = null): mixed
    {
        /** @var SettingsService $settings */
        $settings = app('settings');

        if ($name === null) {
            return $settings;
        }
        $name = str_replace('.', '_', $name);

        return $settings->get($name, $default);
    }
}

if (! function_exists('setting_is_saved')) {
    function setting_is_saved(string $key): bool
    {
        return in_array($key, app('settings')->savedSettings->keys()->toArray());
    }
}

if (! function_exists('translated_setting')) {
    function translated_setting(string $key, mixed $default = null, ?string $locale = null): mixed
    {
        return \App\Models\Admin\Setting::getTranslationsForKey($key, $default, $locale);
    }
}
if (! function_exists('varExport')) {
    function varExport(string $expression, bool $return = false)
    {
        $export = var_export($expression, true);
        $patterns = [
            "/array \(/" => '[',
            "/^([ ]*)\)(,?)$/m" => '$1]$2',
            "/=>[ ]?\n[ ]+\[/" => '=> [',
            "/([ ]*)(\'[^\']+\') => ([\[\'])/" => '$1$2 => $3',
        ];
        $export = preg_replace(array_keys($patterns), array_values($patterns), $export);
        if ((bool) $return) {
            return $export;
        } else {
            echo $export;
        }
    }
}

if (! function_exists('basket')) {
    function basket(bool $force = true)
    {
        return \App\Models\Store\Basket\Basket::getBasket($force);
    }
}

if (! function_exists('is_installed')) {
    function is_installed(): bool
    {
        return file_exists(storage_path('installed'));
    }
}

if (! function_exists('is_demo')) {
    function is_demo(): bool
    {
        return file_exists(storage_path('demo'));
    }
}

if (! function_exists('theme_default_mode')) {
    function theme_default_mode(): string
    {
        return setting('theme_default_mode') ?: (app('theme')->getTheme()->json['default_theme_mode'] ?? 'light');
    }
}

if (! function_exists('is_darkmode')) {
    function is_darkmode(bool $admin = false): bool
    {
        $switchMode = setting('theme_switch_mode', 'both');
        if ($switchMode == 'dark') {
            return true;
        }
        if (! $admin && $switchMode == 'light') {
            return false;
        }
        if ($user = auth($admin ? 'admin' : 'web')->user()) {
            return (bool) $user->dark_mode;
        }

        return (bool) \Illuminate\Support\Facades\Session::get('dark_mode', theme_default_mode() == 'dark');
    }
}

if (! function_exists('darkmode_html_class')) {
    function darkmode_html_class(bool $admin = false): string
    {
        return is_darkmode($admin) ? 'dark' : '';
    }
}

if (! function_exists('is_gdpr_compliment')) {
    function is_gdpr_compliment(): bool
    {
        if (auth('web')->check()) {
            return auth('web')->user()->gdpr_compliment;
        }
        if (\Illuminate\Support\Facades\Session::get('gdpr_compliment', false)) {
            return true;
        }

        return false;
    }
}
if (! function_exists('is_lightmode')) {
    function is_lightmode(bool $admin = false): bool
    {
        return ! is_darkmode($admin);
    }
}

if (! function_exists('format_bytes')) {
    function format_bytes(int $bytes, int $decimals = 2, bool $suffix = true)
    {

        $bytes = (int) $bytes;
        if ($bytes >= 1073741824) {
            $bytes = number_format($bytes / 1073741824, $decimals).($suffix ? ' GB' : '');
        } elseif ($bytes >= 1048576) {
            $bytes = number_format($bytes / 1048576, $decimals).($suffix ? ' MB' : '');
        } elseif ($bytes >= 1024) {
            $bytes = number_format($bytes / 1024, $decimals).($suffix ? ' KB' : '');
        } elseif ($bytes > 1) {
            $bytes = $bytes.($suffix ? ' bytes' : '');
        } elseif ($bytes == 1) {
            $bytes = $bytes.($suffix ? ' byte' : '');
        } else {
            $bytes = '0 '.($suffix ? ' byte' : '');
        }

        return $bytes;
    }
}
if (! function_exists('currency')) {
    function currency(): string
    {
        return app(CurrencyService::class)->retrieveCurrency();
    }

    function currency_symbol(?string $currency = null): string
    {
        return app(CurrencyService::class)->get($currency ?? currency())['symbol'];
    }

    function currencies()
    {
        return app(CurrencyService::class)->getCurrencies();
    }

    function tax_percent(?string $iso = null, ?\App\Models\Account\Customer $customer = null, \App\Services\Store\ServiceNature $nature = \App\Services\Store\ServiceNature::Online): float
    {
        return \App\Services\Store\TaxesService::getVatPercent($iso, $customer, $nature);
    }

    function formatted_price(float $price, ?string $currency = null): string
    {
        $currency = $currency ?? currency();
        $locale = $currency == 'USD' ? 'en_US' : 'fr_FR';

        if (! class_exists('NumberFormatter')) {
            return $price.' '.$currency;
        }

        $formatted = (new NumberFormatter($locale, NumberFormatter::CURRENCY))->formatCurrency($price, $currency);

        // The fonts of the PDFs have no narrow no-break space and print "?" in its place.
        return str_replace("\u{202F}", "\u{A0}", $formatted);
    }
}

if (! function_exists('store_price_precision')) {
    function store_price_precision(): int
    {
        return max(2, (int) setting('store_price_precision', 6));
    }
}

if (! function_exists('store_round')) {
    function store_round(float $value, ?int $precision = null): float
    {
        return round($value, $precision ?? store_price_precision());
    }
}

if (! function_exists('module_path')) {
    function module_path(string $uuid, string $path = ''): string
    {
        return app('module')->modulePath($uuid, $path);
    }
}

if (! function_exists('addon_path')) {
    function addon_path(string $uuid, string $path = ''): string
    {
        return app('addon')->addonPath($uuid, $path);
    }
}
if (! function_exists('theme_manager')) {
    function theme_manager(): \App\Theme\ThemeManager
    {
        return app(\App\Theme\ThemeManager::class);
    }
}
if (! function_exists('is_subroute')) {
    function is_subroute($route): bool
    {
        if (is_array($route)) {
            return in_array(request()->path(), $route);
        }
        if ($route instanceof \App\Models\Personalization\MenuLink) {
            $route = $route->trans('url');
        }
        if ($route == '/' || $route == '/client') {
            return request()->path() == '/' || request()->path() == 'client';
        }
        if (Str::startsWith($route, 'http://') || Str::startsWith($route, 'https://')) {
            $route = parse_url($route, PHP_URL_PATH);
        }

        return Str::startsWith('/'.request()->path(), $route);
    }
}
if (! function_exists('ctx_version')) {
    function ctx_version(): string
    {
        return \App\Providers\AppServiceProvider::VERSION;
    }
}
if (! function_exists('is_tax_included')) {

    function is_tax_included()
    {
        return setting('store.mode_tax') == \App\Services\Store\TaxesService::MODE_TAX_INCLUDED;
    }

    function is_tax_excluded()
    {
        return setting('store.mode_tax') == \App\Services\Store\TaxesService::MODE_TAX_EXCLUDED;
    }
}

if (! function_exists('formatted_extension_list')) {
    function formatted_extension_list($string): string
    {
        $extensions = explode(',', $string);
        $appenddot = function ($ext) {
            return '.'.$ext;
        };
        $appenddot = array_map($appenddot, $extensions);

        return implode(', ', $appenddot);
    }
}

if (! function_exists('staff_has_permission')) {
    function staff_has_permission(string $permission): bool
    {
        if (auth('admin')->check()) {
            return auth('admin')->user()->can($permission);
        }

        return false;
    }

    function staff_aborts_permission(string $permission): void
    {
        abort_if(! staff_has_permission($permission), 403);
    }
}
if (! function_exists('current_staff')) {
    /**
     * The staff member who acts, for the records only: administration session, else owner of the application key. Never a customer.
     */
    function current_staff(): ?Admin
    {
        $staff = auth('admin')->user() ?? request()->user();

        return $staff instanceof Admin ? $staff : null;
    }
}
if (! function_exists('report_failure')) {
    /**
     * Reports an unexpected failure; its raw message (paths, SQL, provider replies) is only handed back in debug mode.
     */
    function report_failure(\Throwable $exception): ?string
    {
        report($exception);

        return config('app.debug') ? $exception->getMessage() : null;
    }
}
if (! function_exists('runtime_env')) {
    /**
     * Admin-editable environment value: settings table first, then .env.
     */
    function runtime_env(string $key, mixed $default = null): mixed
    {
        return \App\Core\Environment\RuntimeEnvironment::get($key, $default);
    }
}
if (! function_exists('admin_prefix')) {
    function admin_prefix(?string $path = null): string
    {
        if ($path) {
            return env('ADMIN_PREFIX', 'admin').'/'.$path;
        }

        return env('ADMIN_PREFIX', 'admin');
    }
}
if (! function_exists('theme_config')) {
    function theme_config(string $key, mixed $default = null): mixed
    {
        return app('theme')->getTheme()->config[$key] ?? $default;
    }
}

if (! function_exists('theme_metadata')) {
    function theme_metadata(string $key, mixed $default = null): mixed
    {
        $metadata = app('theme')->getTheme()->json['metadatas'] ?? [];

        return $metadata[$key] ?? $default;
    }
}
if (! function_exists('theme_section')) {
    function theme_section(string $uuid): \App\DTO\Core\Extensions\ThemeSectionDTO
    {
        return app('extension')->getThemeSection($uuid);
    }
}

if (! function_exists('render_theme_sections')) {
    function render_theme_sections()
    {
        $url = request()->path();
        if (! str_starts_with($url, '/')) {
            $url = '/'.$url;
        }

        $themeManager = app('theme');

        return collect($themeManager->getSectionsForUrl($url))->reduce(function (string $html, \App\Models\Personalization\Section $section) use ($themeManager) {
            try {
                $themeManager->setCurrentRenderingSection($section);
                $rendered = $section->toDTO()->render();
            } catch (\Throwable $e) {
                $rendered = '';
            } finally {
                $themeManager->setCurrentRenderingSection(null);
            }

            return $html.$rendered;
        }, '');
    }
}

if (! function_exists('section_config')) {
    /**
     * Get a configuration value for the current rendering section
     *
     * @param  string  $key  The configuration key
     * @param  mixed  $default  Default value if not configured
     */
    function section_config(string $key, mixed $default = null): mixed
    {
        try {
            $section = app('theme')->getCurrentRenderingSection();

            if (! $section) {
                return $default;
            }

            $fieldDef = $section->getFieldDefinition($key);
            $fieldDefault = $fieldDef['default'] ?? $default;

            return $section->getSetting($key, $fieldDefault);
        } catch (\Exception $e) {
            return $default;
        }
    }
}

if (! function_exists('section_config_all')) {
    /**
     * Get all configuration values for the current rendering section
     */
    function section_config_all(): array
    {
        $section = app('theme')->getCurrentRenderingSection();

        if (! $section) {
            return [];
        }

        $fields = $section->getConfigurableFields();
        $config = [];

        foreach ($fields as $field) {
            $config[$field['key']] = $section->getSetting(
                $field['key'],
                $field['default'] ?? null
            );
        }

        return $config;
    }
}

if (! function_exists('extension_view')) {
    function extension_view(string $view, ?string $uuid = null, array $data = [], ?string $file = null)
    {
        if (str_contains(request()->path(), admin_prefix())) {
            View::share('share_prefix', 'admin/');
            if ($uuid == null) {
                // Cela permet de charger les vues dans le dossier resources/themes/default/views et non le thème actif. CF WebhostingProductData
                // Avec les extensions, nous avons le namespace avec la variable $uuid, mais pour les vues de base, nous devons forcer le nom du fichier avec la variable $view
                return view()->file(resource_path($file), $data);
            }

            return view($uuid.'_default::'.$view, $data);
        }
        View::share('share_prefix', '');
        if ($uuid == null) {
            return view($view, $data);
        }

        return view($uuid.'::'.$view, $data);
    }
}

if (! function_exists('theme_asset')) {
    function theme_asset(string $path): string
    {
        return asset('themes/'.app('theme')->getTheme()->uuid.'/'.$path);
    }
}

if (! function_exists('generate_uuid')) {
    function generate_uuid(string $class): string
    {
        $uuid = (string) Str::uuid();
        if ($class::where('uuid', $uuid)->exists()) {
            return generate_uuid($class);
        }

        return $uuid;
    }
}

if (! function_exists('dangerous_content_patterns')) {
    /**
     * Centralized list of regex patterns matching dangerous Blade/PHP
     * constructs that must never appear in user-editable content
     * (sections, email templates, etc.).
     *
     * @return array<string> PCRE patterns
     *
     * @deprecated since 2.17, use `\App\Services\Content\SafeHtml` instead.
     */
    function dangerous_content_patterns(): array
    {
        trigger_error('dangerous_content_patterns() is deprecated since 2.17, use \App\Services\Content\SafeHtml instead.', E_USER_DEPRECATED);

        return [
            '/<\?(?:php|=)?/i',
            '/\?>/i',
            '/@php\b/i',
            '/@endphp\b/i',
            '/@shell\b/i',
            '/\{\!\!.*?\!\!\}/s',
            '/@(include|extends|component|each|includeIf|includeWhen|includeFirst)\s*\(/i',
            '/@(yield|section|stack|push|prepend)\s*\(/i',
            '/\b(?:env|exec|shell_exec|system|passthru|proc_open|popen|pcntl_exec|eval|assert|preg_replace|create_function|require|unlink|fopen|file_get_contents|file_put_contents|file|readfile|base64_decode|gzinflate|gzuncompress|gzdecode|gzcompress|gzdeflate|gzencode|ini_set|set_time_limit|error_reporting|ini_get|ini_restore|ini_alter|unserialize|serialize|var_dump|print_r|debug_backtrace|debug_print_backtrace|dump|die|exit|phpinfo|php_uname|getenv|get_current_user|getmyuid|getmygid|getmypid|getmyinode|getlastmod|getprotobyname|getprotobynumber|getservbyname|getservbyport)\s*\(/i',
            '/\b(?:call_user_func|call_user_func_array|array_map|array_filter|array_walk|array_walk_recursive|array_reduce|forward_static_call|forward_static_call_array|iterator_apply)\s*\(/i',
            '/Closure::fromCallable/i',
            '/\bReflection(?:Function|Method|Class)\b/i',
            '/\)\s*\(/s',
            '/\$\w+\s*\(/s',
            '/\$(?:_ENV|_SERVER|_GET|_POST|_REQUEST|_SESSION|_COOKIE)\b/i',
            '/\.env\b/i',
        ];
    }
}

if (! function_exists('sanitize_content')) {
    /**
     * Strip dangerous Blade/PHP constructs from user-editable content.
     * Each pattern is replaced by an empty string (removal), preserving
     * the rest of the content intact.
     *
     * @deprecated since 2.17, use `\App\Services\Content\SafeHtml` instead.
     */
    function sanitize_content(string $content): string
    {
        trigger_error('sanitize_content() is deprecated since 2.17, use \App\Services\Content\SafeHtml instead.', E_USER_DEPRECATED);

        foreach (dangerous_content_patterns() as $pattern) {
            $content = preg_replace($pattern, '', $content);
        }

        return $content;
    }
}

if (! function_exists('current_locale')) {
    function current_locale(): string
    {
        return app(LocaleService::class)->fetchCurrentLocale();
    }
}

if (! function_exists('has_dangerous_content')) {
    /**
     * @deprecated since 2.17, use `\App\Services\Content\SafeHtml` instead.
     */
    function has_dangerous_content(string $content): bool
    {
        trigger_error('has_dangerous_content() is deprecated since 2.17, use \App\Services\Content\SafeHtml instead.', E_USER_DEPRECATED);

        foreach (dangerous_content_patterns() as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }
}

if (! function_exists('is_sanitized')) {
    /**
     * Returns true when the content IS dangerous, the opposite of what the name says.
     *
     * @deprecated since 2.17, use `\App\Services\Content\SafeHtml` instead.
     */
    function is_sanitized(string $content): bool
    {
        trigger_error('is_sanitized() is deprecated since 2.17 and returns true when the content IS dangerous, use \App\Services\Content\SafeHtml instead.', E_USER_DEPRECATED);

        foreach (dangerous_content_patterns() as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }
}

if (! function_exists('get_group_icon')) {
    function get_group_icon(string $name): string
    {
        $name = mb_strtolower($name, 'UTF-8');
        $name = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        $icon = 'bi bi-cloud text-xl';
        $map = [
            'vps' => 'bi bi-server',
            'hosting' => 'bi bi-globe',
            'hebergement' => 'bi bi-globe',
            'dedicated' => 'bi bi-hdd-rack',
            'dedie' => 'bi bi-hdd-rack',
            'domain' => 'bi bi-globe2',
            'domaine' => 'bi bi-globe2',
            'fivem' => 'bi bi-controller',
            'gmod' => 'bi bi-joystick',
            'garry' => 'bi bi-joystick',
            'ark' => 'bi bi-rocket-takeoff',
            'minecraft' => 'bi bi-box',
            'rust' => 'bi bi-fire',
            'valheim' => 'bi bi-shield',
            'palworld' => 'bi bi-stars',
            'cs2' => 'bi bi-bullseye',
            'csgo' => 'bi bi-bullseye',
            'dayz' => 'bi bi-compass',
            'terraria' => 'bi bi-tree',
            'satisfactory' => 'bi bi-gear',
        ];
        foreach ($map as $key => $cls) {
            if (str_contains($name, $key)) {
                $icon = $cls.' text-xl';
                break;
            }
        }

        if ($icon === 'bi bi-cloud text-xl' && preg_match('/\bmc\b/', $name)) {
            $icon = 'bi bi-box text-xl';
        }

        return $icon;
    }
}

if (! function_exists('sanitize')) {
    function sanitize(string $value): string
    {
        return trim(strip_tags($value));
    }
}

if (! function_exists('rich_text')) {
    /** Formatted content typed by someone: `{{ rich_text($html) }}` keeps its formatting and removes everything active. */
    function rich_text(?string $html): \Illuminate\Support\HtmlString
    {
        return new \Illuminate\Support\HtmlString((string) app(\App\Services\Content\SafeHtml::class)->sanitize($html));
    }
}

if (! function_exists('multiline_text')) {
    /** Plain text typed by someone: `{{ multiline_text($text) }}` shows it as typed, line breaks included. */
    function multiline_text(?string $text): \Illuminate\Support\HtmlString
    {
        return new \Illuminate\Support\HtmlString(nl2br(e($text)));
    }
}

if (! function_exists('is_local_url')) {
    function is_local_url(mixed $url): bool
    {
        if (! is_string($url) || $url === '') {
            return false;
        }
        // Read the target as a browser does: control characters trimmed, tabs and newlines dropped, "\" taken for "/".
        $target = str_replace(['\\', "\t", "\n", "\r"], ['/', '', '', ''], trim(url($url), "\x00..\x20"));

        return in_array(strtolower((string) parse_url($target, PHP_URL_SCHEME)), ['http', 'https'], true)
            && parse_url($target, PHP_URL_HOST) === parse_url(url('/'), PHP_URL_HOST);
    }
}

if (! function_exists('secure_redirect')) {
    function secure_redirect(string $url): \Illuminate\Http\RedirectResponse
    {
        return redirect(is_local_url($url) ? $url : url('/'));
    }
}

if (! function_exists('form_field_id')) {
    function form_field_id(string $name, ?string $id = null): string
    {
        $used = request()->attributes->get('form_field_ids', []);
        if ($id === null || $id === '') {
            $base = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $name), '-') ?: 'field';
            $id = $base;
            for ($suffix = 2; isset($used[$id]); $suffix++) {
                $id = $base.'-'.$suffix;
            }
        }
        $used[$id] = true;
        request()->attributes->set('form_field_ids', $used);

        return $id;
    }
}

if (! function_exists('form_field_key')) {
    /** Dotted key under which Laravel keeps the error and the sent value of a field. */
    function form_field_key(string $name): string
    {
        return rtrim(str_replace(['[', ']'], ['.', ''], $name), '.');
    }
}

if (! function_exists('form_field_value')) {
    /** What was sent for a field of one value, or else its saved value. */
    function form_field_value(string $name, mixed $saved = null): mixed
    {
        $sent = old(form_field_key($name), $saved);

        return is_array($sent) ? $saved : $sent;
    }
}
