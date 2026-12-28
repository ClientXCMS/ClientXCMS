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

namespace App\Http\Controllers\Admin\Core;

use App\Helpers\Countries;
use App\Http\Controllers\Controller;
use App\Models\Admin\Permission;
use App\Services\Core\LocaleService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminLocalesController extends Controller
{
    public function index()
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $locales = LocaleService::getLocales(false);
        $enabledCountries = Countries::enabledCodes();
        $countries = Countries::allNames();
        $enabledCountryNames = [];

        foreach ($enabledCountries as $code) {
            if (isset($countries[$code])) {
                $enabledCountryNames[$code] = $countries[$code];
            }
        }

        $countries = $enabledCountryNames + $countries;
        $card = app('settings')->getCards()->firstWhere('uuid', 'core');
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', 'locales');
        \View::share('current_card', $card);
        \View::share('current_item', $item);

        return view('admin.locales.index', compact('locales', 'countries', 'enabledCountries'));
    }

    public function download(string $locale)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $existing = LocaleService::getLocales(false)[$locale] ?? null;
        if (! $existing) {
            abort(404);
        }
        try {
            LocaleService::downloadFiles($locale);

            return back()->with('success', __('admin.locales.download_success'));
        } catch (\Exception $e) {
            return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
        }
    }

    public function toggle(string $locale)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $existing = LocaleService::getLocales(false)[$locale] ?? null;
        if (! $existing) {
            abort(404);
        }
        LocaleService::toggleLocale($locale);

        return back();
    }

    public function countries(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $validated = $request->validate([
            'countries' => ['required', 'array', 'min:1'],
            'countries.*' => ['required', 'string', Rule::in(array_keys(Countries::allNames()))],
        ]);

        Countries::setEnabledCodes($validated['countries']);

        return back()->with('success', __('admin.locales.countries_saved'));
    }
}
