<?php

namespace Tests\Feature\Admin\Settings;

use App\Core\Auth\PasswordPolicy;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Services\Auth\CaptchaVerifier;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SettingsSecurityApiRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private bool $prefixSetByTest = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
    }

    protected function tearDown(): void
    {
        if ($this->prefixSetByTest) {
            unset($_SERVER['ADMIN_PREFIX'], $_ENV['ADMIN_PREFIX']);
            putenv('ADMIN_PREFIX');
        }
        parent::tearDown();
    }

    public function test_security_page_offers_the_api_sign_up_setting(): void
    {
        $this->performAdminAction('get', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))
            ->assertOk()
            ->assertSee(__('admin.settings.core.security.fields.allow_api_registration'))
            ->assertSee('name="allow_api_registration"', false);
    }

    public function test_the_api_sign_up_setting_says_it_needs_the_client_api(): void
    {
        $page = $this->performAdminAction('get', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))
            ->assertOk()
            ->assertSee(__('admin.settings.core.security.fields.allow_api_registration_help'))
            ->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*name="allow_api_registration"[^>]*aria-describedby="([^"]+)"/', $page);
        preg_match('/<input[^>]*name="allow_api_registration"[^>]*aria-describedby="([^"]+)"/', $page, $match);
        $this->assertStringContainsString('id="'.$match[1].'"', $page);
        $this->assertMatchesRegularExpression('/<input[^>]*name="force_login_client"[^>]*>/', $page);
        preg_match('/<input[^>]*name="force_login_client"[^>]*>/', $page, $withoutHelp);
        $this->assertStringNotContainsString('aria-describedby', $withoutHelp[0]);
    }

    public function test_security_settings_save_an_opened_api_sign_up(): void
    {
        $this->saveSecurity(['allow_api_registration' => 'true'])->assertSessionHasNoErrors();

        $this->assertSame('true', $this->stored());
    }

    public function test_security_settings_save_a_closed_api_sign_up_when_the_box_is_unticked(): void
    {
        DB::table('settings')->updateOrInsert(['name' => 'allow_api_registration'], ['value' => 'true']);

        $this->saveSecurity([])->assertSessionHasNoErrors();

        $this->assertSame('false', $this->stored());
    }

    public function test_security_page_no_longer_offers_the_automatic_sign_up_confirmation(): void
    {
        $this->performAdminAction('get', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))
            ->assertOk()
            ->assertSee('name="allow_registration"', false)
            ->assertDontSee('name="auto_confirm_registration"', false);
    }

    public function test_security_settings_no_longer_store_the_automatic_sign_up_confirmation(): void
    {
        $this->saveSecurity(['auto_confirm_registration' => 'true'])->assertSessionHasNoErrors();

        $this->assertSame('false', $this->stored());
        $this->assertFalse(DB::table('settings')->where('name', 'auto_confirm_registration')->exists());
    }

    public function test_security_settings_accept_the_captcha_providers_the_application_can_verify(): void
    {
        $keys = ['captcha_site_key' => 'site', 'captcha_secret_key' => 'test-secret'];
        foreach (['none', 'recaptcha', 'hcaptcha', 'cloudflare'] as $driver) {
            $this->saveSecurity(['captcha_driver' => $driver] + $keys)->assertSessionHasNoErrors();

            $this->assertSame($driver, $this->stored('captcha_driver'));
        }

        foreach (['other', 'reCAPTCHA', ''] as $driver) {
            $this->saveSecurity(['captcha_driver' => $driver] + $keys)->assertSessionHasErrors('captcha_driver');

            $this->assertSame('cloudflare', $this->stored('captcha_driver'));
        }
    }

    public function test_security_page_offers_the_captcha_providers_that_the_setting_accepts(): void
    {
        $page = $this->performAdminAction('get', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<select[^>]*name="captcha_driver".*?<\/select>/s', $page, $select));
        preg_match_all('/<option[^>]*value="([^"]*)"/', $select[0], $options);
        $this->assertEqualsCanonicalizing(['none', ...CaptchaVerifier::drivers()], $options[1]);
    }

    private function saveSecurity(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->administrator(), 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->put(route('admin.settings.security.security'), $extra + $this->securityPayload());
    }

    private function administrator(): Admin
    {
        return $this->createAdminWithPermissions([Permission::MANAGE_SETTINGS]);
    }

    private function securityPayload(): array
    {
        // Same ADMIN_PREFIX as env() reads, so saving never rewrites the environment file.
        $prefix = (string) env('ADMIN_PREFIX', '');
        if ($prefix === '') {
            $prefix = 'admin';
            $this->prefixSetByTest = true;
            $_SERVER['ADMIN_PREFIX'] = $_ENV['ADMIN_PREFIX'] = $prefix;
            putenv('ADMIN_PREFIX='.$prefix);
        }

        return [
            'hash_driver' => config('hashing.driver'),
            PasswordPolicy::SETTING => PasswordPolicy::STANDARD,
            'captcha_driver' => 'none',
            'admin_prefix' => $prefix,
            'mfa_sms_driver' => 'log',
            'allow_registration' => 'true',
        ];
    }

    private function stored(string $name = 'allow_api_registration'): ?string
    {
        return DB::table('settings')->where('name', $name)->value('value');
    }
}
