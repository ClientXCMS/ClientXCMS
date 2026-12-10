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

namespace App\Services\Account;

use App\Helpers\Countries;
use App\Rules\PhoneRule;
use App\Rules\ZipCode;
use App\Services\Core\LocaleService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\Unique;

class AccountEditService
{
    public const NO_ANGLE_BRACKETS_RULE = 'regex:/^[^<>]*$/';

    /**
     * Get validation rules for customer data.
     *
     * @param  string  $country  The country code for phone/zipcode validation
     * @param  bool  $email  Whether to include email validation rules
     * @param  bool  $password  Whether to include password validation rules
     * @param  int|null  $except  Customer ID to exclude from unique checks
     */
    public static function rules(string $country, bool $email = false, bool $password = false, ?int $except = null): array
    {
        $phoneRule = (new PhoneRule)->country(...array_keys(Countries::names()));

        $rules = [
            'firstname' => ['required', 'string', 'max:50', self::NO_ANGLE_BRACKETS_RULE],
            'lastname' => ['required', 'string', 'max:50', self::NO_ANGLE_BRACKETS_RULE],
            'address' => ['required', 'string', 'max:250', self::NO_ANGLE_BRACKETS_RULE],
            'address2' => ['nullable', 'string', 'max:250', self::NO_ANGLE_BRACKETS_RULE],
            'city' => ['required', 'string', 'max:250', self::NO_ANGLE_BRACKETS_RULE],
            'phone' => ['nullable', 'max:30', $phoneRule, Rule::unique('customers', 'phone')->ignore($except)],
            'zipcode' => ['required', 'string', 'max:255', new ZipCode($country)],
            'region' => ['required', 'string', 'max:250', self::NO_ANGLE_BRACKETS_RULE],
            'country' => ['required', 'string', 'max:255', Rule::in(array_keys(Countries::names()))],
            'company_name' => ['nullable', 'string', 'max:255', self::NO_ANGLE_BRACKETS_RULE],
            'billing_details' => ['nullable', 'string', 'max:255', self::NO_ANGLE_BRACKETS_RULE],
            'locale' => ['nullable', 'string', 'max:255', Rule::in(array_keys(LocaleService::getLocalesNames()))],
        ];
        if ($email) {
            $rules['email'] = [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique('customers')->ignore($except),
                function ($attribute, $value, $fail) {
                    if (str_contains($value, '+') && ! setting('allow_plus_in_email', false)) {
                        $fail('The :attribute must not contain the character "+".');
                    }
                    if (! self::isHostDomain(Str::afterLast($value, '@'))) {
                        $fail('validation.email')->translate();
                    }
                },
            ];
        }
        if ($password) {
            $rules['password'] = ['required', 'string', 'confirmed', Password::defaults()];
        }

        return $rules;
    }

    // Uniqueness is checked only once the rest of the form is valid, so an incomplete sign-up never tells whether an email or phone has an account.
    public static function registrationValidator(array $data, array $rules): \Illuminate\Validation\Validator
    {
        $withoutUnique = array_map(fn ($fieldRules) => is_array($fieldRules) ? array_filter($fieldRules, fn ($rule) => ! $rule instanceof Unique) : $fieldRules, $rules);
        $validator = Validator::make($data, $withoutUnique);
        if ($validator->fails()) {
            return $validator;
        }
        // Only the uniqueness rules run again, so costly rules (breached password lookup) run once; "nullable" keeps an empty phone out of the lookup.
        $uniqueOnly = array_map(fn ($fieldRules) => is_array($fieldRules) ? array_filter($fieldRules, fn ($rule) => $rule instanceof Unique || $rule === 'nullable') : [], $rules);

        return Validator::make($data, $uniqueOnly);
    }

    // Compared in lower case, and the domain is read after the last "@": a quoted local part may contain one.
    public static function isBannedEmail(?string $email): bool
    {
        $bannedEmails = collect(explode(',', (string) setting('banned_emails', '')))->map(fn ($banned) => strtolower(trim($banned)))->filter();
        $candidate = strtolower(trim((string) $email));

        return $bannedEmails->contains($candidate) || $bannedEmails->contains(Str::afterLast($candidate, '@'));
    }

    // RFC 5321: a deliverable domain is a host name or an address literal, never a comment or a bracketed name.
    private static function isHostDomain(string $domain): bool
    {
        if (filter_var(preg_replace('/^\[(ipv6:)?|\]$/i', '', $domain), FILTER_VALIDATE_IP)) {
            return true;
        }

        return $domain !== '' && filter_var(idn_to_ascii($domain) ?: $domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    public static function saveCurrentCustomer(array $all): bool
    {
        $filtred = [
            'firstname' => $all['firstname'],
            'lastname' => $all['lastname'],
            'address' => $all['address'],
            'address2' => $all['address2'],
            'city' => $all['city'],
            'zipcode' => $all['zipcode'],
            'phone' => $all['phone'],
            'region' => $all['region'],
            'country' => $all['country'],
        ];
        foreach (['company_name', 'billing_details'] as $legacyBillingField) {
            if (array_key_exists($legacyBillingField, $all)) {
                $filtred[$legacyBillingField] = $all[$legacyBillingField];
            }
        }
        if (isset($all['locale']) && LocaleService::isValideLocale($all['locale'])) {
            $filtred['locale'] = $all['locale'];
        }
        $customer = auth('web')->user();

        return $customer->update($filtred);
    }
}
