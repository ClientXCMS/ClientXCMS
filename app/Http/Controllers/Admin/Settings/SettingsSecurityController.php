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

namespace App\Http\Controllers\Admin\Settings;

use App\Core\Auth\MigratingHashManager;
use App\Core\Auth\PasswordPolicy;
use App\Core\Environment\RuntimeEnvironment;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Services\Auth\CaptchaVerifier;
use App\Services\Auth\MfaConfig;
use App\Support\SecretInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;

class SettingsSecurityController
{
    private const SMS_SECRETS = ['mfa_sms_twilio_token', 'mfa_sms_ovh_application_secret', 'mfa_sms_ovh_consumer_key'];

    public function showSecuritySettings()
    {
        // Offering a driver this PHP build cannot produce would break every password write
        $drivers = array_intersect_key([
            'argon' => 'Argon - For Migrated instances',
            'bcrypt' => 'Bcrypt',
            'argon2id' => 'Argon2id',
        ], array_flip(MigratingHashManager::availableDrivers()));
        $captcha = [
            'none' => 'None',
            'recaptcha' => 'Google reCAPTCHA',
            'hcaptcha' => 'hCaptcha',
            'cloudflare' => 'Cloudflare turnstile',
        ];
        $smsDrivers = \App\Services\Auth\SmsService::availableDrivers();
        $passwordSecurityLevels = array_combine(PasswordPolicy::LEVELS, array_map(
            fn (string $level) => __("admin.settings.core.security.password_levels.{$level}"),
            PasswordPolicy::LEVELS
        ));

        return view('admin.settings.core.security', compact('drivers', 'captcha', 'smsDrivers', 'passwordSecurityLevels'));
    }

    public function storeSecurity(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_SETTINGS);
        $smsDriver = $request->input('mfa_sms_driver', 'log');
        $smsRules = [];
        try {
            $gateway = \App\Services\Auth\SmsService::make($smsDriver);
            $smsRules = $gateway->rules($request->all());
        } catch (\Throwable $e) {
        }

        $rules = [
            'hash_driver' => ['required', 'string', Rule::in(MigratingHashManager::availableDrivers())],
            'allow_reset_password' => 'nullable|string|in:true,false',
            'allow_registration' => 'nullable|string|in:true,false',
            'allow_api_registration' => 'nullable|string|in:true,false',
            'force_login_client' => 'nullable|string|in:true,false',
            'force_2fa_client' => 'nullable|string|in:true,false',
            'force_2fa_admin' => 'nullable|string|in:true,false',
            'passkeys_enabled' => 'nullable|string|in:true,false',
            'allow_plus_in_email' => 'nullable|string|in:true,false',
            'password_timeout' => 'nullable|integer|min:0|max:'.RequireAdminPassword::MAX_TIMEOUT_SECONDS,
            PasswordPolicy::SETTING => ['required', 'string', Rule::in(PasswordPolicy::LEVELS)],
            'banned_emails' => 'nullable|string',
            'captcha_driver' => ['required', 'string', Rule::in(['none', ...CaptchaVerifier::drivers()])],
            'admin_prefix' => 'required|string',
            'captcha_site_key' => [new RequiredIf($request->captcha_driver != 'none')],
            'captcha_secret_key' => [new RequiredIf($request->captcha_driver != 'none')],
            'gdrp_cookies_privacy_link' => ['nullable', 'string', 'url'],
            'register_toslink' => ['nullable', 'string', 'page_link'],
            'gdpr_purge_inactive_days' => ['nullable', 'integer', 'min:0'],
            'gdpr_purge_scheduled' => 'nullable|string|in:true,false',
            'purge_deleted_records' => 'nullable|string|in:true,false',
            'mfa_sms_driver' => 'required|string',
        ] + MfaConfig::rules();

        // A secret of a provider that is not in use can still be replaced or removed.
        $rules += array_fill_keys(self::SMS_SECRETS, 'nullable|string');
        $data = Validator::make(SecretInput::fillSettings($request, ['captcha_secret_key', ...self::SMS_SECRETS]), array_merge($rules, $smsRules))->validate();

        $pendingEnv = RuntimeEnvironment::put([
            'HASH_DRIVER' => $data['hash_driver'],
            'ADMIN_PREFIX' => $data['admin_prefix'],
        ]);
        $data['allow_reset_password'] = $data['allow_reset_password'] ?? 'false';
        $data['allow_registration'] = $data['allow_registration'] ?? 'false';
        $data['allow_api_registration'] = $data['allow_api_registration'] ?? 'false';
        $data['force_login_client'] = $data['force_login_client'] ?? 'false';
        $data['force_2fa_client'] = $data['force_2fa_client'] ?? 'false';
        $data['force_2fa_admin'] = $data['force_2fa_admin'] ?? 'false';
        $data['passkeys_enabled'] = $data['passkeys_enabled'] ?? 'false';
        $data['allow_plus_in_email'] = $data['allow_plus_in_email'] ?? 'false';
        $data['gdpr_purge_scheduled'] = $data['gdpr_purge_scheduled'] ?? 'false';
        $data['purge_deleted_records'] = $data['purge_deleted_records'] ?? 'false';
        Setting::updateSettings($data);

        return redirect()->back()
            ->with('success', __('admin.settings.core.security.success'))
            ->with('warning', RuntimeEnvironment::pendingWarning($pendingEnv));
    }
}
