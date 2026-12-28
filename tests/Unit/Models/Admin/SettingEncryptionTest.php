<?php

namespace Tests\Unit\Models\Admin;

use App\Models\ActionLog;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'smtp-secret-value';

    private const WEBHOOK = 'https://192.0.2.10/api/webhooks/123456/wh-token-under-test';

    private const NEWLY_SECRET = ['helpdesk_webhook_url', 'webhook_renewal_url', 'store_checkout_webhook_url', 'app_license_refresh_token'];

    private const UPGRADE_MIGRATION = '2026_12_10_000001_encrypt_webhook_urls_and_license_token';

    public function test_a_sensitive_setting_is_not_stored_in_clear(): void
    {
        Setting::updateSettings(['mail_smtp_password' => self::SECRET], null, false);

        $stored = DB::table('settings')->where('name', 'mail_smtp_password')->value('value');

        $this->assertNotSame(self::SECRET, $stored, 'the secret must not be readable straight from the table');
        $this->assertStringNotContainsString(self::SECRET, (string) $stored);
    }

    public function test_a_sensitive_setting_reads_back_in_clear(): void
    {
        Setting::updateSettings(['mail_smtp_password' => self::SECRET], null, false);

        $this->assertSame(self::SECRET, Setting::where('name', 'mail_smtp_password')->first()->value);
    }

    public function test_an_ordinary_setting_stays_in_clear(): void
    {
        Setting::updateSettings(['app_name' => 'Cerbonix'], null, false);

        $this->assertSame('Cerbonix', DB::table('settings')->where('name', 'app_name')->value('value'));
    }

    public function test_a_value_written_before_encryption_is_still_readable(): void
    {
        DB::table('settings')->insert(['name' => 'captcha_secret_key', 'value' => 'legacy-clear-value']);

        $this->assertSame('legacy-clear-value', Setting::where('name', 'captcha_secret_key')->first()->value);
    }

    public function test_saving_twice_does_not_encrypt_twice(): void
    {
        Setting::updateSettings(['mfa_sms_twilio_token' => self::SECRET], null, false);
        $setting = Setting::where('name', 'mfa_sms_twilio_token')->first();
        $setting->save();

        $this->assertSame(self::SECRET, Setting::where('name', 'mfa_sms_twilio_token')->first()->value);
    }

    public function test_a_newly_listed_secret_is_masked_in_the_audit_trail(): void
    {
        Setting::updateSettings(['mfa_sms_twilio_token' => 'old-token'], null, false);
        Setting::updateSettings(['mfa_sms_twilio_token' => self::SECRET]);

        $entries = DB::table('action_log_entries')->where('attribute', 'mfa_sms_twilio_token')->get();

        $this->assertNotEmpty($entries, 'changing a setting must leave a trace');
        foreach ($entries as $entry) {
            $this->assertSame('Encrypted', $entry->new_value, 'the audit trail must mask the value of a secret setting');
            $this->assertNotSame(self::SECRET, $entry->old_value);
        }
    }

    public function test_webhook_urls_and_the_license_token_are_not_stored_in_clear(): void
    {
        foreach (self::NEWLY_SECRET as $name) {
            Setting::updateSettings([$name => self::WEBHOOK], null, false);

            $this->assertStringNotContainsString('wh-token-under-test', (string) DB::table('settings')->where('name', $name)->value('value'), $name);
            $this->assertSame(self::WEBHOOK, Setting::where('name', $name)->first()->value, $name);
        }
    }

    public function test_a_webhook_url_change_is_masked_in_the_audit_trail(): void
    {
        Setting::updateSettings(['helpdesk_webhook_url' => self::WEBHOOK, 'app_name' => 'Example']);

        $this->assertSame(0, DB::table('action_log_entries')->where('new_value', 'like', '%wh-token-under-test%')->count(), 'the webhook credential must not reach the audit trail');
        $this->assertSame('Example', DB::table('action_log_entries')->where('attribute', 'app_name')->value('new_value'));
    }

    public function test_a_runtime_secret_change_is_masked_in_the_audit_trail(): void
    {
        Setting::updateSettings(['env_stripe_private_key' => self::SECRET, 'app_name' => 'Example']);

        $this->assertSame(0, DB::table('action_log_entries')->where('new_value', 'like', '%'.self::SECRET.'%')->count());
        $this->assertSame('Example', DB::table('action_log_entries')->where('attribute', 'app_name')->value('new_value'));
    }

    public function test_upgrading_encrypts_values_saved_before_they_were_secret(): void
    {
        foreach (self::NEWLY_SECRET as $name) {
            DB::table('settings')->insert(['name' => $name, 'value' => self::WEBHOOK]);
        }
        DB::table('settings')->insert(['name' => 'app_name', 'value' => 'Example']);
        Setting::updateSettings(['helpdesk_webhook_url' => self::WEBHOOK], null, false);

        $this->replayUpgrade();
        $this->replayUpgrade();

        foreach (self::NEWLY_SECRET as $name) {
            $this->assertStringNotContainsString('wh-token-under-test', (string) DB::table('settings')->where('name', $name)->value('value'), $name);
            $this->assertSame(self::WEBHOOK, Setting::where('name', $name)->first()->value, $name);
        }
        $this->assertSame('Example', DB::table('settings')->where('name', 'app_name')->value('value'));
    }

    public function test_upgrading_masks_values_already_in_the_audit_trail(): void
    {
        $logId = DB::table('action_logs')->insertGetId(['action' => ActionLog::SETTINGS_UPDATED, 'model' => Setting::class, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('action_log_entries')->insert([
            ['action_log_id' => $logId, 'attribute' => 'helpdesk_webhook_url', 'old_value' => null, 'new_value' => self::WEBHOOK],
            ['action_log_id' => $logId, 'attribute' => 'app_name', 'old_value' => 'Old', 'new_value' => 'Example'],
        ]);

        $this->replayUpgrade();

        $this->assertSame(0, DB::table('action_log_entries')->where('new_value', 'like', '%wh-token-under-test%')->count());
        $this->assertSame('Example', DB::table('action_log_entries')->where('attribute', 'app_name')->value('new_value'));
    }

    private function replayUpgrade(): void
    {
        // An install upgraded from 2.17 has not run this release's migrations yet.
        DB::table('migrations')->where('migration', self::UPGRADE_MIGRATION)->delete();
        $this->assertSame(0, Artisan::call('migrate'));
    }
}
