<?php

namespace Tests\Feature\Security;

use App\Core\Environment\RuntimeEnvironment;
use App\Models\ActionLog;
use App\Models\ActionLogEntries;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RuntimeEnvironmentSecretStorageTest extends TestCase
{
    use RefreshDatabase;

    private ?string $tempDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->tempDir !== null) {
                @unlink($this->tempDir.'/.env');
                @rmdir($this->tempDir);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_every_secret_key_is_encrypted_at_rest(): void
    {
        $values = collect(RuntimeEnvironment::SECRET_KEYS)->mapWithKeys(fn (string $key) => [$key => 'fake-value-'.strtolower($key)])->all();

        RuntimeEnvironment::put($values);

        foreach ($values as $key => $value) {
            $raw = DB::table('settings')->where('name', RuntimeEnvironment::settingName($key))->value('value');
            $this->assertNotNull($raw, $key);
            $this->assertStringNotContainsString($value, $raw, $key);
            $this->assertSame($value, decrypt($raw, false), $key);
            $this->assertSame($value, runtime_env($key), $key);
        }
    }

    public function test_non_secret_value_is_stored_as_plain_text(): void
    {
        RuntimeEnvironment::put(['STRIPE_PUBLIC_KEY' => 'pk_fake_public']);

        $this->assertSame('pk_fake_public', DB::table('settings')->where('name', 'env_stripe_public_key')->value('value'));
    }

    public function test_secret_imported_from_env_file_is_encrypted_at_rest(): void
    {
        $path = $this->writeEnvFile("MOLLIE_KEY=fake_mollie_value\nSTRIPE_PUBLIC_KEY=pk_fake_import\n");

        $imported = RuntimeEnvironment::importFromEnvFile($path);

        $this->assertEqualsCanonicalizing(['MOLLIE_KEY', 'STRIPE_PUBLIC_KEY'], $imported);
        $raw = DB::table('settings')->where('name', 'env_mollie_key')->value('value');
        $this->assertStringNotContainsString('fake_mollie_value', $raw);
        $this->assertSame('fake_mollie_value', decrypt($raw, false));
        $this->assertSame('pk_fake_import', DB::table('settings')->where('name', 'env_stripe_public_key')->value('value'));
    }

    public function test_cleared_value_does_not_fall_back_to_environment(): void
    {
        Setting::updateSettings(['env_store_vat_country' => null, 'env_mail_password' => null], null, false);
        $this->setProcessEnv('STORE_VAT_COUNTRY', 'BE');
        $this->setProcessEnv('MAIL_PASSWORD', 'fake-env-password');
        $this->assertSame('BE', runtime_env('STORE_VAT_COUNTRY'));
        $this->assertSame('fake-env-password', runtime_env('MAIL_PASSWORD'));

        RuntimeEnvironment::put(['STORE_VAT_COUNTRY' => 'DE', 'MAIL_PASSWORD' => 'fake-stored-password']);
        $this->assertSame('DE', runtime_env('STORE_VAT_COUNTRY'));
        $this->assertSame('fake-stored-password', runtime_env('MAIL_PASSWORD'));

        RuntimeEnvironment::put(['STORE_VAT_COUNTRY' => '', 'MAIL_PASSWORD' => '']);
        $this->assertSame('', runtime_env('STORE_VAT_COUNTRY', 'FR'));
        $this->assertSame('', runtime_env('MAIL_PASSWORD'));
        RuntimeEnvironment::applyToConfig();
        $this->assertSame('', config('mail.mailers.smtp.password'));
    }

    public function test_action_log_never_holds_secret_values(): void
    {
        $values = collect(RuntimeEnvironment::SECRET_KEYS)->mapWithKeys(fn (string $key) => [$key => 'fake-logged-'.strtolower($key)])->all();

        RuntimeEnvironment::put($values + ['STORE_VAT_COUNTRY' => 'fake-country']);

        $log = ActionLog::where('action', ActionLog::SETTINGS_UPDATED)->latest('id')->first();
        $this->assertNotNull($log);
        $dump = json_encode($log->getAttributes()).json_encode(ActionLogEntries::where('action_log_id', $log->id)->get()->toArray());
        $this->assertStringContainsString('fake-country', $dump);
        foreach ($values as $key => $value) {
            $this->assertStringNotContainsString($value, $dump, $key);
        }
    }

    private function setProcessEnv(string $key, string $value): void
    {
        $previous = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        $this->beforeApplicationDestroyed(function () use ($key, $previous) {
            $previous[0] === false ? putenv($key) : putenv("{$key}={$previous[0]}");
            if ($previous[1] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $previous[1];
            }
            if ($previous[2] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previous[2];
            }
        });
    }

    private function writeEnvFile(string $content): string
    {
        $this->tempDir = sys_get_temp_dir().'/runtime-env-test-'.bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0700, true);
        file_put_contents($this->tempDir.'/.env', $content);

        return $this->tempDir.'/.env';
    }
}
