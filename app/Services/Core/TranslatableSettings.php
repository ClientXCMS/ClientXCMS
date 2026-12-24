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

use App\Models\Admin\Permission;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TranslatableSettings
{
    /** Permission and value rules shared by the page of each setting and by its translations. */
    public const DECLARED = [
        'theme_home_title' => [Permission::MANAGE_PERSONALIZATION, 'string|max:255'],
        'theme_home_subtitle' => [Permission::MANAGE_PERSONALIZATION, 'string|max:255'],
        'theme_home_title_meta' => [Permission::MANAGE_PERSONALIZATION, 'string|max:255'],
        'theme_footer_description' => [Permission::MANAGE_PERSONALIZATION, 'string|max:1000'],
        'seo_site_title' => [Permission::MANAGE_SETTINGS, 'string|max:1000'],
        'checkout_toslink' => [Permission::MANAGE_SETTINGS, 'string|page_link'],
        'app_address' => [Permission::MANAGE_SETTINGS, 'string|max:1000'],
        'invoice_terms' => [Permission::MANAGE_SETTINGS, 'string|max:1000'],
    ];

    public static function rules(string $key): string
    {
        return self::DECLARED[$key][1];
    }

    /** The keys shown by a settings page, signed: it is how the page of an extension declares its own settings. */
    public static function declare(array $keys): string
    {
        return Crypt::encryptString(json_encode(array_values($keys)));
    }

    /**
     * Refuses the whole request before anything is written.
     *
     * @param  array<string, array<string, mixed>>  $translations  values by locale, then by setting
     *
     * @throws ValidationException
     */
    public function check(array $translations, mixed $declared = null): void
    {
        $keys = collect($translations)->flatMap(fn (array $values) => array_keys($values))->unique();
        $keys->each(fn (string|int $key) => staff_aborts_permission(self::DECLARED[$key][0] ?? Permission::MANAGE_PERSONALIZATION));

        $shown = $this->shownKeys($declared);
        $errors = [];
        foreach ($translations as $locale => $values) {
            foreach ($values as $key => $value) {
                if (! isset(self::DECLARED[$key]) && ! in_array($key, $shown, true)) {
                    $errors["translations.{$locale}.{$key}"] = __('admin.locales.setting_not_translatable', ['setting' => $key]);

                    continue;
                }
                $validator = Validator::make(['value' => $value], ['value' => 'nullable|'.(self::DECLARED[$key][1] ?? 'string')], [], ['value' => $key]);
                if ($validator->fails()) {
                    $errors["translations.{$locale}.{$key}"] = $validator->errors()->all();
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function shownKeys(mixed $declared): array
    {
        try {
            return is_string($declared) ? (array) json_decode(Crypt::decryptString($declared), true) : [];
        } catch (DecryptException) {
            return [];
        }
    }
}
