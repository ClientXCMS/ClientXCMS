<?php

namespace Tests\Feature\Security;

use App\Core\Environment\RuntimeEnvironment;
use App\Http\Middleware\RequireAdminPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Whoever chooses the mail server or the address of the site receives the password reset links of the
 * administrators: the "manage settings" permission alone is not enough.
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
        // The page writes bootstrap values to the environment file: a scratch one here.
        $this->directory = sys_get_temp_dir().'/settings-test-'.uniqid();
        mkdir($this->directory, 0700);
        file_put_contents($this->directory.'/scratch', "APP_NAME=shop\nAPP_URL=https://shop.example\nAPP_ENV=production\nAPP_DEBUG=false\n");
        $this->environmentFile = [$this->app->environmentPath(), $this->app->environmentFile()];
        $this->app->useEnvironmentPath($this->directory);
        $this->app->loadEnvironmentFrom('scratch');
        RuntimeEnvironment::put(['MAIL_MAILER' => 'smtp', 'MAIL_HOST' => 'smtp.shop.example', 'MAIL_PASSWORD' => 'stored-smtp-pass']);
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

    private function environment(): array
    {
        return \Dotenv\Dotenv::parse(file_get_contents($this->directory.'/scratch'));
    }

    private function assertTransport(string $host, string $url): void
    {
        $this->assertSame(['smtp', $host], [RuntimeEnvironment::get('MAIL_MAILER'), RuntimeEnvironment::get('MAIL_HOST')]);
        $this->assertSame($url, $this->environment()['APP_URL']);
    }

    // This route asks for a confirmed password: the session carries it.
    private function saveEmail(array $data, array $permissions = ['*']): TestResponse
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->performAdminAction('PUT', route('admin.settings.core.email'), $data, $permissions);
    }

    public function test_limited_role_cannot_change_the_mail_server_nor_the_address_of_the_site(): void
    {
        foreach (self::TRANSPORT + ['mail_disable_mail' => '1'] as $field => $value) {
            $this->saveEmail(self::TEXTS + [$field => $value], self::LIMITED)
                ->assertJsonValidationErrors($field);
        }
        $this->assertTransport('smtp.shop.example', 'https://shop.example');
    }

    public function test_limited_role_still_saves_the_texts_and_the_sender(): void
    {
        $page = $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'mail']), [], self::LIMITED)->assertOk();
        $page->assertSee('name="mail_from_name"', false)->assertDontSee('name="mail_smtp', false)->assertDontSee('name="mail_domain"', false)->assertDontSee('stored-smtp-pass');

        $this->saveEmail(self::TEXTS, self::LIMITED)->assertRedirect()->assertSessionHas('success');

        $this->assertSame('New name', RuntimeEnvironment::get('MAIL_FROM_NAME'));
        $this->assertSame('stored-smtp-pass', RuntimeEnvironment::get('MAIL_PASSWORD'));
        $this->assertTransport('smtp.shop.example', 'https://shop.example');
    }

    public function test_full_administrator_changes_the_mail_server_and_the_address(): void
    {
        $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'mail']))->assertOk()
            ->assertSee('name="mail_smtp_host"', false)->assertSee('name="mail_domain"', false);

        $this->saveEmail(self::TEXTS + self::TRANSPORT + ['mail_domain_confirmation' => 'https://other.example'])->assertRedirect()->assertSessionHas('success');

        $this->assertTransport('8.8.8.8', 'https://other.example');
    }

    public static function mistypedAddresses(): array
    {
        return [
            'no scheme' => ['shop.example.org', 'shop.example.org'], 'a word' => ['test', 'test'], 'no host' => ['https://', 'https://'],
            'another scheme' => ['ftp://shop.example.org', 'ftp://shop.example.org'], 'credentials' => ['https://user@shop.example.org', 'https://user@shop.example.org'],
            'a query' => ['https://shop.example.org?x=1', 'https://shop.example.org?x=1'], 'a line break' => ["https://shop.example.org\nX=1", "https://shop.example.org\nX=1"],
            'not confirmed' => ['https://shpo.example', null], 'confirmed differently' => ['https://shpo.example', 'https://shop.example'],
        ];
    }

    #[DataProvider('mistypedAddresses')]
    public function test_a_mistyped_address_of_the_site_is_refused(string $address, ?string $confirmation): void
    {
        $this->saveEmail(['mail_domain' => $address, 'mail_domain_confirmation' => $confirmation] + self::TEXTS)
            ->assertJsonValidationErrors('mail_domain');

        $this->assertTransport('smtp.shop.example', 'https://shop.example');
    }

    public function test_the_present_address_of_the_site_needs_no_confirmation(): void
    {
        foreach (['https://shop.example', 'shop.example'] as $present) {
            config(['app.url' => $present]);

            $this->saveEmail(['mail_domain' => $present] + self::TEXTS + self::TRANSPORT)
                ->assertRedirect()->assertSessionHas('success');
            $this->assertSame($present, $this->environment()['APP_URL']);
        }
    }

    public function test_only_a_full_administrator_switches_the_debug_mode_on(): void
    {
        $settings = ['app_name' => 'Renamed', 'app_timezone' => 'Europe/Paris', 'app_default_locale' => 'fr_FR'];
        $environment = ['app_env' => 'local', 'app_debug' => 'true'];
        $save = fn (array $data, array $permissions) => $this->performAdminAction('PUT', route('admin.settings.core.app'), $data, $permissions);

        $save($settings + $environment, ['admin.show_invoices'])->assertForbidden();
        $save($settings + $environment, self::LIMITED)->assertJsonValidationErrors(['app_env', 'app_debug']);
        $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'app']), [], self::LIMITED)->assertOk()
            ->assertSee('name="app_name"', false)->assertDontSee('name="app_debug"', false);
        $save($settings, self::LIMITED)->assertRedirect()->assertSessionHas('success');
        $this->assertSame(['Renamed', 'production', 'false'], [$this->environment()['APP_NAME'], $this->environment()['APP_ENV'], $this->environment()['APP_DEBUG']]);

        $save($settings + $environment, ['*'])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(['local', 'true'], [$this->environment()['APP_ENV'], $this->environment()['APP_DEBUG']]);
    }
}
