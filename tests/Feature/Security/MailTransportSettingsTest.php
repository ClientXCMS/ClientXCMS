<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The mail server, the address of the site and the debug mode are set by an administrator role. Staff who
 * manage the settings keep the texts and the sender.
 */
class MailTransportSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const LIMITED = ['admin.manage_settings'];

    private const TEXTS = [
        'mail_from_address' => 'noreply@shop.example', 'mail_from_name' => 'New name', 'mail_salutation' => 'Regards', 'mail_greeting' => 'Hello',
    ];

    private const TRANSPORT = [
        'mail_domain' => 'https://other.example', 'mail_smtp_enable' => '1', 'mail_smtp_host' => '8.8.8.8', 'mail_smtp_port' => 2525,
        'mail_smtp_username' => 'user', 'mail_smtp_password' => 'pass', 'mail_smtp_encryption' => 'none',
    ];

    private string $directory;

    private array $environmentFile;

    protected function setUp(): void
    {
        parent::setUp();
        // The page writes to the environment file: a scratch one here.
        $this->directory = sys_get_temp_dir().'/settings-test-'.uniqid();
        mkdir($this->directory, 0700);
        file_put_contents($this->directory.'/scratch', "APP_NAME=shop\nAPP_URL=https://shop.example\nAPP_ENV=production\nAPP_DEBUG=false\nMAIL_MAILER=smtp\nMAIL_HOST=smtp.shop.example\nMAIL_PASSWORD=stored-smtp-pass\n");
        $this->environmentFile = [$this->app->environmentPath(), $this->app->environmentFile()];
        $this->app->useEnvironmentPath($this->directory);
        $this->app->loadEnvironmentFrom('scratch');
        setting()->set(['mail_smtp_password' => 'stored-smtp-pass', 'mail_domain' => 'https://shop.example']);
    }

    protected function tearDown(): void
    {
        $this->app->useEnvironmentPath($this->environmentFile[0]);
        $this->app->loadEnvironmentFrom($this->environmentFile[1]);
        array_map(unlink(...), glob($this->directory.'/*'));
        rmdir($this->directory);
        parent::tearDown();
    }

    private function environment(string ...$keys): array
    {
        $values = \Dotenv\Dotenv::parse(file_get_contents($this->directory.'/scratch'));

        return array_map(fn (string $key) => $values[$key] ?? null, $keys);
    }

    private function assertTransport(string $host, string $url): void
    {
        $this->assertSame(['smtp', $host, $url], $this->environment('MAIL_MAILER', 'MAIL_HOST', 'APP_URL'));
    }

    public function test_limited_role_does_not_set_the_mail_server_nor_the_address_of_the_site(): void
    {
        foreach (self::TRANSPORT + ['mail_disable_mail' => '1'] as $field => $value) {
            $this->performAdminAction('PUT', route('admin.settings.core.email'), self::TEXTS + [$field => $value], self::LIMITED)
                ->assertJsonValidationErrors($field);
        }
        $this->assertTransport('smtp.shop.example', 'https://shop.example');
    }

    public function test_limited_role_saves_the_texts_and_the_sender(): void
    {
        $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'mail']), [], self::LIMITED)->assertOk()
            ->assertSee('name="mail_from_name"', false)->assertDontSee('name="mail_smtp', false)->assertDontSee('name="mail_domain"', false)->assertDontSee('stored-smtp-pass');

        $this->performAdminAction('PUT', route('admin.settings.core.email'), self::TEXTS, self::LIMITED)->assertRedirect()->assertSessionHas('success');

        $this->assertSame(['New name', 'stored-smtp-pass'], $this->environment('MAIL_FROM_NAME', 'MAIL_PASSWORD'));
        $this->assertTransport('smtp.shop.example', 'https://shop.example');
    }

    public function test_full_administrator_sets_the_mail_server_and_the_address(): void
    {
        $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'mail']))->assertOk()
            ->assertSee('name="mail_smtp_host"', false)->assertSee('name="mail_domain"', false);

        $this->performAdminAction('PUT', route('admin.settings.core.email'), self::TEXTS + self::TRANSPORT)->assertRedirect()->assertSessionHas('success');

        $this->assertTransport('8.8.8.8', 'https://other.example');
    }

    public function test_environment_and_debug_mode_are_set_by_a_full_administrator(): void
    {
        $settings = ['app_name' => 'Renamed', 'app_timezone' => 'Europe/Paris', 'app_default_locale' => 'fr_FR'];
        $environment = ['app_env' => 'local', 'app_debug' => 'true'];
        $save = fn (array $data, array $permissions) => $this->performAdminAction('PUT', route('admin.settings.core.app'), $data, $permissions);

        $save($settings + $environment, ['admin.show_invoices'])->assertForbidden();
        $save($settings + $environment, self::LIMITED)->assertJsonValidationErrors(['app_env', 'app_debug']);
        $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'app']), [], self::LIMITED)->assertOk()
            ->assertSee('name="app_name"', false)->assertDontSee('name="app_debug"', false);
        $save($settings, self::LIMITED)->assertRedirect()->assertSessionHas('success');
        $this->assertSame(['Renamed', 'production', 'false'], $this->environment('APP_NAME', 'APP_ENV', 'APP_DEBUG'));

        $save($settings + $environment, ['*'])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(['local', 'true'], $this->environment('APP_ENV', 'APP_DEBUG'));
    }
}
