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

namespace App\Services\Auth;

/**
 * Single source of truth for MFA tunables. Reads runtime settings
 * (DB-backed via setting()) first, falls back to config('mfa.*'). Use
 * this everywhere instead of hard-coding magic numbers in the trait.
 *
 * Settings precedence: setting(key) > config(path) > default.
 */
final class MfaConfig
{
    /** Editable on the Security page: path in config/mfa.php, lowest and highest value. */
    public const LIMITS = [
        'mfa_email_max_attempts' => ['email.max_attempts', 1, 20],
        'mfa_email_max_cycles' => ['email.max_cycles', 1, 20],
        'mfa_email_cooldown_minutes' => ['email.cooldown_minutes', 1, 1440],
        'mfa_email_code_ttl_minutes' => ['email.code_ttl_minutes', 1, 60],
        'mfa_device_max_attempts' => ['device.max_attempts', 1, 20],
        'mfa_device_lock_minutes' => ['device.lock_minutes', 1, 1440],
        'mfa_sms_daily_cap' => ['sms.daily_cap', 0, 100],
        'mfa_sms_code_ttl_minutes' => ['sms.code_ttl_minutes', 1, 60],
        'mfa_trusted_devices_max' => ['trusted_devices.max_entries', 0, 100],
        'trust_device_days' => ['trusted_devices.default_lifetime_days', 1, 365],
    ];

    public static function limit(string $setting): int
    {
        [$path, $lowest] = self::LIMITS[$setting];

        return max($lowest, (int) self::resolve($setting, 'mfa.'.$path, $lowest));
    }

    public static function rules(): array
    {
        return array_map(fn (array $limit) => "nullable|integer|between:{$limit[1]},{$limit[2]}", self::LIMITS);
    }

    public static function emailMaxAttempts(): int
    {
        return self::limit('mfa_email_max_attempts');
    }

    public static function emailMaxCycles(): int
    {
        return self::limit('mfa_email_max_cycles');
    }

    public static function emailCooldownMinutes(): int
    {
        return self::limit('mfa_email_cooldown_minutes');
    }

    public static function emailCodeTtlMinutes(): int
    {
        return self::limit('mfa_email_code_ttl_minutes');
    }

    public static function deviceFactorMaxAttempts(): int
    {
        return self::limit('mfa_device_max_attempts');
    }

    public static function deviceFactorLockMinutes(): int
    {
        return self::limit('mfa_device_lock_minutes');
    }

    public static function smsDailyCap(): int
    {
        return self::limit('mfa_sms_daily_cap');
    }

    public static function smsCodeTtlMinutes(): int
    {
        return self::limit('mfa_sms_code_ttl_minutes');
    }

    public static function smsDefaultDriver(): string
    {
        return (string) self::resolve('mfa_sms_driver', 'mfa.sms.default_driver', 'log');
    }

    public static function trustedDevicesMax(): int
    {
        return self::limit('mfa_trusted_devices_max');
    }

    public static function trustedDeviceLifetimeDays(): int
    {
        return self::limit('trust_device_days');
    }

    public static function forceFor(string $guard): bool
    {
        $key = $guard === 'admin' ? 'force_2fa_admin' : 'force_2fa_client';
        $configPath = $guard === 'admin' ? 'mfa.force.admin' : 'mfa.force.client';
        $raw = self::resolve($key, $configPath, false);

        return in_array($raw, ['true', true, 1, '1'], true);
    }

    /**
     * Resolve setting() then config() then default. setting() may
     * return null when the row is missing.
     */
    private static function resolve(string $settingKey, string $configPath, mixed $default): mixed
    {
        $fromSetting = setting($settingKey);
        if ($fromSetting !== null && $fromSetting !== '') {
            return $fromSetting;
        }

        return config($configPath, $default);
    }
}
