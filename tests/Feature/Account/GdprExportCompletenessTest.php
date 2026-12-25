<?php

namespace Tests\Feature\Account;

use App\Models\Account\Customer;
use App\Models\Account\CustomerNote;
use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Services\Account\GdprExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class GdprExportCompletenessTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::factory()->create();
    }

    protected function tearDown(): void
    {
        $dir = storage_path('app/'.GdprExportService::STORAGE_DIR.'/'.$this->customer->id);
        foreach (glob($dir.'/*.zip') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);

        parent::tearDown();
    }

    public function test_the_trusted_devices_are_exported(): void
    {
        $this->customer->trustTwoFactorIp('203.0.113.9', 'Mozilla/5.0 Firefox');

        $metadata = $this->entry('metadata.json');

        $this->assertStringContainsString('203.0.113.9', $metadata, 'A trusted device is an ip and a browser kept on file: that is data about the person');
        $this->assertStringContainsString('Firefox', $metadata);
    }

    public function test_the_authentication_secrets_are_never_exported(): void
    {
        $this->customer->twoFactorEnable('JBSWY3DPEHPK3PXP');
        $this->customer->attachMetadata('some_extension_api_key', 'extension-secret-value');

        $metadata = $this->entry('metadata.json');

        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $metadata, 'Handing the second factor back in an archive defeats the second factor');
        $this->assertStringNotContainsString('2fa_recovery_codes', $metadata);
        $this->assertStringNotContainsString('extension-secret-value', $metadata, 'A key an extension called a secret must not ride along either');
    }

    public function test_each_secret_is_left_out_of_the_archive_and_hidden_from_staff(): void
    {
        $secrets = [
            'panel_password' => 'password-value-under-test',
            'sso_key' => 'key-value-under-test',
            'some_api_token' => 'token-value-under-test',
            'oauth_client_secret' => 'secret-value-under-test',
            'email_verification_code' => 'code-value-under-test',
            'social_github_refresh_token' => 'refresh-value-under-test',
            'Post_Install_SSH_Executor' => 'executor-value-under-test',
            'secret_answer_hint' => 'answer-value-under-test',
        ];
        foreach ($secrets as $key => $value) {
            $this->customer->attachMetadata($key, $value);
        }

        $metadata = $this->entry('metadata.json');
        $serialized = json_encode($this->customer->fresh()->metadata) ?: '';

        $this->assertSame([], array_keys(array_filter($secrets, fn ($value) => str_contains($metadata, $value))), 'No secret goes in the archive');
        $this->assertSame([], array_keys(array_filter($secrets, fn ($value) => str_contains($serialized, $value))), 'No secret is shown to staff');
    }

    public function test_personal_data_kept_from_staff_is_still_exported(): void
    {
        $personal = [
            'social_github' => 'provider-id-under-test',
            'social_github_email' => 'linked-address-under-test',
            'Social_GitLab' => 'legacy-spelling-under-test',
            'signup_social' => 'signup-flag-under-test',
            '2fa_email_burned_at' => 'burned-date-under-test',
        ];
        foreach ($personal as $key => $value) {
            $this->customer->attachMetadata($key, $value);
        }

        $metadata = $this->entry('metadata.json');
        $serialized = json_encode($this->customer->fresh()->metadata) ?: '';

        $this->assertSame([], array_keys(array_filter($personal, fn ($value) => ! str_contains($metadata, $value))), 'Data about the person goes in the archive');
        $this->assertSame([], array_keys(array_filter($personal, fn ($value) => str_contains($serialized, $value))), 'Internal sign-in state stays hidden from staff');
    }

    public function test_sign_in_code_counters_and_dates_are_exported_and_stay_hidden_from_staff(): void
    {
        $state = [
            '2fa_email_code_attempts' => 'attempts-under-test',
            '2fa_email_code_expires_at' => 'email-expiry-under-test',
            '2fa_sms_code_expires_at' => 'sms-expiry-under-test',
        ];
        $codes = [
            '2fa_email_code' => 'email-code-under-test',
            '2fa_sms_code' => 'sms-code-under-test',
            '2fa_recovery_codes' => 'recovery-codes-under-test',
            '2fa_email_code_attempts_token' => 'near-name-under-test',
        ];
        foreach ($state + $codes as $key => $value) {
            $this->customer->attachMetadata($key, $value);
        }

        $metadata = $this->entry('metadata.json');
        $serialized = json_encode($this->customer->fresh()->metadata) ?: '';

        $this->assertSame([], array_keys(array_filter($state, fn ($value) => ! str_contains($metadata, $value))), 'Counters and dates go in the archive');
        $this->assertSame([], array_keys(array_filter($codes, fn ($value) => str_contains($metadata, $value))), 'No code goes in the archive');
        $this->assertSame([], array_keys(array_filter($state + $codes, fn ($value) => str_contains($serialized, $value))), 'Sign-in state stays hidden from staff');
    }

    public function test_the_passkeys_are_exported_without_their_credential(): void
    {
        $this->customer->passkeys()->create([
            'name' => 'Yubikey',
            'credential_id' => 'credential-id-under-test',
            'credential' => ['publicKey' => 'not-for-the-archive'],
        ]);

        $passkeys = $this->entry('passkeys.json');

        $this->assertStringContainsString('Yubikey', $passkeys, 'API tokens were listed, passkeys were not, although both are ways in');
        $this->assertStringNotContainsString('not-for-the-archive', $passkeys);
    }

    public function test_the_baskets_are_exported(): void
    {
        Basket::create([
            'uuid' => 'basket-under-test',
            'user_id' => (string) $this->customer->id,
            'ip_address' => '203.0.113.4',
        ]);

        $baskets = $this->entry('baskets.json');

        $this->assertStringContainsString('basket-under-test', $baskets);
        $this->assertStringContainsString('203.0.113.4', $baskets, 'A basket keeps the address the order was started from');
    }

    public function test_the_staff_notes_stay_internal(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        CustomerNote::create([
            'customer_id' => $this->customer->id,
            'author_id' => \App\Models\Admin\Admin::first()->id,
            'content' => 'Called about the invoice, sounded annoyed.',
        ]);

        $manifest = $this->entry('manifest.json');

        $this->assertStringNotContainsString('staff_notes', $manifest);
        $this->assertStringNotContainsString('sounded annoyed', $this->entry('metadata.json'));
    }

    public function test_the_manifest_lists_the_new_files(): void
    {
        $manifest = json_decode($this->entry('manifest.json'), true);

        $this->assertSame(3, $manifest['export_version']);
        foreach (['metadata.json', 'passkeys.json', 'baskets.json'] as $file) {
            $this->assertContains($file, $manifest['files']);
        }
    }

    public function test_the_fiscal_profile_is_exported(): void
    {
        $fiscal = [
            'customer_type' => 'business', 'tax_subject_status' => 'vat_liable', 'legal_name' => 'Example SARL', 'siren' => '123456789', 'siret' => '12345678900011',
            'vat_number' => 'FR32123456789', 'tax_registration_number' => 'TAX-1', 'company_country' => 'BE', 'rna_number' => 'W123456789',
            'is_public_entity' => true, 'chorus_service_code' => 'SERVICE-1', 'chorus_commitment_number' => 'ENG-1',
        ];
        $this->customer->forceFill($fiscal + ['vat_number_validated_at' => '2026-01-02 03:04:05'])->saveQuietly();

        $exported = json_decode($this->entry('profile.json'), true)['fiscal_profile'];

        $this->assertEquals($fiscal, array_intersect_key($exported, $fiscal));
        $this->assertStringStartsWith('2026-01-02', $exported['vat_number_validated_at']);
        $this->assertArrayHasKey('evidence', $exported);
    }

    public function test_the_accepted_terms_are_exported(): void
    {
        $this->customer->forceFill(['terms_accepted_at' => '2026-12-01 10:00:00', 'terms_accepted_link' => 'https://example.com/terms'])->save();

        $profile = json_decode($this->entry('profile.json'), true);

        $this->assertStringStartsWith('2026-12-01', (string) ($profile['terms_accepted_at'] ?? ''));
        $this->assertSame('https://example.com/terms', $profile['terms_accepted_link'] ?? null);
    }

    public function test_the_sale_terms_accepted_with_an_invoice_are_exported(): void
    {
        Invoice::factory()->create(['customer_id' => $this->customer->id])
            ->forceFill(['terms_accepted_at' => '2026-12-01 10:00:00', 'terms_accepted_link' => 'https://example.com/sale-terms'])->saveQuietly();

        $invoice = json_decode($this->entry('invoices.json'), true)[0];

        $this->assertStringStartsWith('2026-12-01', (string) ($invoice['terms_accepted_at'] ?? ''));
        $this->assertSame('https://example.com/sale-terms', $invoice['terms_accepted_link'] ?? null);
    }

    private function entry(string $name): string
    {
        $path = app(GdprExportService::class)->buildArchive($this->customer->fresh());

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(storage_path('app/'.$path)) === true, 'The archive must open');
        $content = $zip->getFromName($name);
        $zip->close();

        $this->assertNotFalse($content, sprintf('%s is missing from the archive', $name));

        return $content;
    }
}
