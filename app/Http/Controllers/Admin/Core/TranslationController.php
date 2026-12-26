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

use App\Http\Controllers\Controller;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Traits\Translatable;
use App\Services\Core\LocaleService;
use App\Services\Core\TranslatableSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TranslationController extends Controller
{
    public function storeTranslations(Request $request)
    {
        $model = $request->input('model');
        staff_aborts_permission($this->isTranslatable($model) ? $model::translationPermission() : Permission::MANAGE_PERSONALIZATION);
        $validated = $request->validate([
            ...$this->translationRules(),
            // The class name comes from the request: only accept translatable models. Settings have their own route, with their own rules.
            'model' => ['required', function ($attribute, $value, $fail) {
                if (! $this->isTranslatable($value)) {
                    $fail(__('validation.in', ['attribute' => $attribute]));
                }
            }],
            'model_id' => 'required|integer',
        ]);
        LocaleService::storeTranslations($validated['model'], $validated['model_id'], $validated['translations']);

        return back()->with('success', __('admin.locales.translations_saved'));
    }

    public function storeSettingsTranslations(Request $request, TranslatableSettings $settings)
    {
        abort_unless(staff_has_permission(Permission::MANAGE_PERSONALIZATION) || staff_has_permission(Permission::MANAGE_SETTINGS), 403);
        $validated = $request->validate([
            'translations' => 'required|array',
            'translations.*' => 'array',
        ]);
        try {
            $settings->check($validated['translations'], $request->input('declared'));
        } catch (ValidationException $e) {
            $request->session()->flash('error', e(collect($e->errors())->flatten()->implode(' ')));
            throw $e;
        }
        LocaleService::storeSettingsTranslations($validated['translations']);

        return back()->with('success', __('admin.locales.translations_saved'));
    }

    // [locale => [key => text]], known locales only.
    private function translationRules(): array
    {
        return [
            'translations' => ['required', 'array:'.implode(',', array_keys(LocaleService::getLocalesNames(false)))],
            'translations.*' => ['array'],
            'translations.*.*' => ['nullable', 'string'],
        ];
    }

    private function isTranslatable(mixed $class): bool
    {
        return is_string($class) && class_exists($class) && is_subclass_of($class, Model::class)
            && in_array(Translatable::class, class_uses_recursive($class), true) && ! is_a($class, Setting::class, true);
    }
}
