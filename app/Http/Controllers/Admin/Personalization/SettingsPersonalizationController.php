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

namespace App\Http\Controllers\Admin\Personalization;

use App\Http\Controllers\Concerns\ManagesSettingUploads;
use App\Http\Controllers\Controller;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Personalization\MenuLink;
use App\Services\Content\SafeHtml;
use App\Services\Core\TranslatableSettings;
use App\Theme\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsPersonalizationController extends Controller
{
    use ManagesSettingUploads;

    public function showFrontMenu()
    {
        $menus = MenuLink::where('type', 'front')
            ->whereNull('parent_id')
            ->orderBy('position')
            ->with(['children' => function ($query) {
                $query->orderBy('position')->with(['children' => function ($q) {
                    $q->orderBy('position');
                }]);
            }])
            ->get();

        $menuData = $this->getMenuEditorData('front');

        return view('admin.personalization.settings.front', array_merge([
            'menus' => $menus,
        ], $menuData));
    }

    public function showCustomMenu(string $type)
    {
        staff_aborts_permission(Permission::MANAGE_PERSONALIZATION);
        $menus = MenuLink::where('type', $type)->whereNull('parent_id')->orderBy('position')->get();

        $card = app('settings')->getCards()->firstWhere('uuid', 'personalization');
        if (! $card) {
            abort(404);
        }

        return view('admin.personalization.settings.custom', [
            'menus' => $menus,
            'type' => $type,
            'current_card' => $card,
        ]);
    }

    public function showBottomMenu()
    {
        $menus = MenuLink::where('type', 'bottom')
            ->whereNull('parent_id')
            ->orderBy('position')
            ->with(['children' => function ($query) {
                $query->orderBy('position')->with(['children' => function ($q) {
                    $q->orderBy('position');
                }]);
            }])
            ->get();

        $menuData = $this->getMenuEditorData('bottom');

        return view('admin.personalization.settings.bottom', array_merge([
            'menus' => $menus,
        ], $menuData));
    }

    /**
     * Get common data needed for the menu inline editor.
     */
    private function getMenuEditorData(string $type): array
    {
        $supportDropdown = app('theme')->getTheme()->supportOption(
            $type === 'front' ? 'menu_dropdown' : 'multi_footer_columns'
        );

        $linkTypes = [
            'link' => __('personalization.menu_links.link'),
            'new_tab' => __('personalization.menu_links.new_tab'),
        ];

        if ($supportDropdown) {
            $linkTypes['dropdown'] = __('personalization.menu_links.dropdown');
        }

        return [
            'roles' => [
                'all' => __('personalization.menu_links.allowed_roles.all'),
                'staff' => __('personalization.menu_links.allowed_roles.staff'),
                'customer' => __('personalization.menu_links.allowed_roles.customer'),
                'logged' => __('personalization.menu_links.allowed_roles.logged'),
            ],
            'linkTypes' => $linkTypes,
            'supportDropDropdown' => $supportDropdown,
        ];
    }

    public function storeBottomMenu(Request $request, SafeHtml $safeHtml)
    {
        staff_aborts_permission(Permission::MANAGE_PERSONALIZATION);
        $this->validate($request, [
            'theme_footer_description' => 'required|'.TranslatableSettings::rules('theme_footer_description'),
            'theme_footer_topheberg' => ['nullable', 'string', 'max:1000'],
        ]);
        // Both are rendered without escaping by the themes, so they are cleaned
        // here rather than guarded by a list of things to forbid.
        Setting::updateSettings($safeHtml->sanitizeKeys([
            'theme_footer_description' => $request->get('theme_footer_description'),
            'theme_footer_topheberg' => $request->get('theme_footer_topheberg'),
        ], ['theme_footer_description', 'theme_footer_topheberg']));

        return redirect()->back();
    }

    public function storeSeoSettings(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        // Scripts run on every public page, administrators included: only an administrator role may set them.
        $canSetScripts = (bool) auth('admin')->user()->role->is_admin;
        $data = $this->validate($request, [
            'seo_headscripts' => ['nullable', 'string', 'max:65535', Rule::prohibitedIf(! $canSetScripts)],
            'seo_description' => 'nullable|string|max:1000',
            'seo_keywords' => 'nullable|string|max:1000',
            'seo_footscripts' => ['nullable', 'string', 'max:65535', Rule::prohibitedIf(! $canSetScripts)],
            'seo_themecolor' => 'nullable|hex_color',
            'seo_disablereferencement' => 'in:true,false',
            'seo_site_title' => 'required|'.TranslatableSettings::rules('seo_site_title'),
            'seo_og_title' => 'nullable|string|max:200',
            'seo_og_description' => 'nullable|string|max:300',
            'seo_og_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',
            'seo_twitter_handle' => 'nullable|string|max:50',
        ]);
        $data['seo_disablereferencement'] = $data['seo_disablereferencement'] ?? 'false';
        if (! $canSetScripts) {
            unset($data['seo_headscripts'], $data['seo_footscripts']);
        }

        if ($request->hasFile('seo_og_image')) {
            $currentFile = setting('seo_og_image');
            $this->deleteSettingUpload($currentFile);
            $file = 'og-image.'.$request->file('seo_og_image')->guessExtension();
            $data['seo_og_image'] = $request->file('seo_og_image')->storeAs('public'.DIRECTORY_SEPARATOR.'uploads', $file);
        } else {
            unset($data['seo_og_image']);
        }

        if ($request->input('remove_seo_og_image') === 'true') {
            $this->deleteSettingUpload(setting('seo_og_image'));
            $data['seo_og_image'] = null;
        }
        $this->cleanupUnusedUploads('og-image', array_key_exists('seo_og_image', $data) ? $data['seo_og_image'] : setting('seo_og_image'), 'public'.DIRECTORY_SEPARATOR.'uploads');

        Setting::updateSettings($data);
        \Cache::delete('seo_head');
        \Cache::delete('seo_footer');

        return redirect()->back()->with('success', __('personalization.seo.success'));
    }

    public function showSeoSettings()
    {
        return view('admin.personalization.settings.seo');
    }

    public function showHomeSettings()
    {
        return view('admin.personalization.settings.home');
    }

    public function storeHomeSettings(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_PERSONALIZATION);
        $data = $this->validate($request, [
            'theme_home_title' => 'required|'.TranslatableSettings::rules('theme_home_title'),
            'theme_home_subtitle' => 'required|'.TranslatableSettings::rules('theme_home_subtitle'),
            'theme_home_image' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'theme_home_enabled' => 'in:true,false',
            'theme_home_title_meta' => 'required|'.TranslatableSettings::rules('theme_home_title_meta'),
            'theme_home_redirect_route' => 'nullable|string|max:255',
        ]);
        if ($request->hasFile('theme_home_image')) {
            $currentFile = \setting('theme_home_image');
            $this->deleteSettingUpload($currentFile);
            $file = 'home.'.$request->file('theme_home_image')->guessExtension();
            $file = $request->file('theme_home_image')->storeAs('public'.DIRECTORY_SEPARATOR.'uploads', $file);
            $data['theme_home_image'] = $file;
        }

        if ($request->remove_theme_home_image == 'true') {
            $this->deleteSettingUpload(\setting('theme_home_image'));
            $data['theme_home_image'] = null;
            unset($data['remove_theme_home_image']);
        }
        $this->cleanupUnusedUploads('home', array_key_exists('theme_home_image', $data) ? $data['theme_home_image'] : \setting('theme_home_image'), 'public'.DIRECTORY_SEPARATOR.'uploads');
        $data['theme_home_enabled'] = $data['theme_home_enabled'] ?? 'false';
        Setting::updateSettings($data);

        return redirect()->back()->with('success', __('personalization.home.success'));
    }

    public function showPrimaryColors()
    {
        $theme = ThemeManager::getColorsArray();
        $primary_color = $theme['600'];
        $secondary_color = $theme['400'];

        return view('admin.personalization.settings.primary', [
            'primary_color' => $primary_color,
            'secondary_color' => $secondary_color,
        ]);
    }

    public function storePrimaryColors(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_PERSONALIZATION);
        $this->validate($request, [
            'theme_primary' => 'required|string|max:7',
            'theme_secondary' => 'required|string|max:7',
        ]);
        $file = storage_path('app'.DIRECTORY_SEPARATOR.'theme.json');
        $theme = [
            '50' => '#f0f5ff',
            '100' => '#e5edff',
            '200' => '#cddbfe',
            '300' => '#b4c6fc',
            '400' => $request->get('theme_secondary'),
            '500' => '#6875f5',
            '600' => $request->get('theme_primary'),
            '700' => $this->darkenHex($request->get('theme_primary'), 0.15),
            '800' => '#42389d',
            '900' => '#362f78',
        ];
        file_put_contents($file, json_encode($theme));
        Setting::updateSettings([
            'theme_switch_mode' => $request->get('theme_switch_mode'),
        ]);

        // No Tailwind rebuild needed: colors resolve at request time via shared.theme-color-vars.
        return redirect()->back()->with('success', __('personalization.config.success'));
    }

    private function darkenHex(string $hex, float $percent): string
    {
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        $darken = fn (int $channel) => (int) max(0, round($channel * (1 - $percent)));

        return sprintf('#%02x%02x%02x', $darken($r), $darken($g), $darken($b));
    }
}
