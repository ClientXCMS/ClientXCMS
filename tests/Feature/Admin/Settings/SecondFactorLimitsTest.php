<?php

namespace Tests\Feature\Admin\Settings;

use App\Core\Auth\PasswordPolicy;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Setting;
use App\Services\Auth\MfaConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecondFactorLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const READERS = [
        'mfa_email_max_attempts' => 'emailMaxAttempts', 'mfa_email_max_cycles' => 'emailMaxCycles', 'mfa_email_cooldown_minutes' => 'emailCooldownMinutes', 'mfa_email_code_ttl_minutes' => 'emailCodeTtlMinutes',
        'mfa_device_max_attempts' => 'deviceFactorMaxAttempts', 'mfa_device_lock_minutes' => 'deviceFactorLockMinutes', 'mfa_sms_daily_cap' => 'smsDailyCap', 'mfa_sms_code_ttl_minutes' => 'smsCodeTtlMinutes',
        'mfa_trusted_devices_max' => 'trustedDevicesMax', 'trust_device_days' => 'trustedDeviceLifetimeDays',
    ];

    public function test_each_limit_of_the_second_factor_is_shown_and_saved_by_the_security_page(): void
    {
        $values = array_combine(array_keys(self::READERS), range(11, 20));

        $this->save($values)->assertSessionHasNoErrors();
        $page = $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))->assertOk()->getContent();

        foreach (self::READERS as $name => $reader) {
            $this->assertSame($values[$name], MfaConfig::{$reader}(), $name);
            $label = 'admin.settings.core.security.mfa.fields.'.$name;
            $this->assertNotSame($label, __($label));
            $this->assertMatchesRegularExpression('/<label for="('.$name.'\d+)"[^>]*>'.preg_quote(e(__($label)), '/').'.*?<input type="number"\s+value="'.$values[$name].'" name="'.$name.'" id="\1"/s', $page);
        }
    }

    public function test_a_limit_out_of_its_bounds_is_refused(): void
    {
        $this->save(array_fill_keys(array_keys(self::READERS), -1))->assertJsonValidationErrors(array_keys(self::READERS));
        $this->save(array_fill_keys(array_keys(self::READERS), 100000))->assertJsonValidationErrors(array_keys(self::READERS));
    }

    public function test_an_emptied_limit_goes_back_to_the_configuration(): void
    {
        Setting::updateSettings(['mfa_email_max_attempts' => 8]);

        $this->save(['mfa_email_max_attempts' => ''])->assertSessionHasNoErrors();

        $this->assertSame(config('mfa.email.max_attempts'), MfaConfig::emailMaxAttempts());
    }

    public function test_a_stored_limit_never_goes_under_its_lowest_value(): void
    {
        Setting::updateSettings(array_fill_keys(array_keys(self::READERS), '-5'));

        foreach (self::READERS as $name => $reader) {
            $this->assertSame(in_array($name, ['mfa_sms_daily_cap', 'mfa_trusted_devices_max'], true) ? 0 : 1, MfaConfig::{$reader}(), $name);
        }
    }

    private function save(array $data)
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('PUT', route('admin.settings.security.security'), $data + [
            'hash_driver' => config('hashing.driver'), 'admin_prefix' => admin_prefix(), 'captcha_driver' => 'none', 'mfa_sms_driver' => 'log', PasswordPolicy::SETTING => PasswordPolicy::LEVELS[0],
        ]);
    }
}
