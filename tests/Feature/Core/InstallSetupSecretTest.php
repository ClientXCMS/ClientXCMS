<?php

namespace Tests\Feature\Core;

use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InstallSetupSecretTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*/translations/*' => Http::response('{}'), 'raw.githubusercontent.com/*' => Http::response('', 404)]);
        // A fresh storage folder without the installed marker, with the install routes mounted as RouteServiceProvider does.
        $this->storage = sys_get_temp_dir().'/install-setup-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->storage);
        $this->app->useStoragePath($this->storage);
        Route::middleware('web')->prefix('install')->name('install.')->group(base_path('routes/install.php'));
        app('router')->getRoutes()->refreshNameLookups();
        Admin::query()->forceDelete();
        if (! Role::query()->exists()) {
            Role::create(['name' => 'Administrator', 'level' => 100, 'is_admin' => true]);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    public function test_settings_page_asks_only_for_the_setup_code_without_revealing_it(): void
    {
        $response = $this->get('/install/settings')->assertOk()->assertSee('name="setup_secret"', false)->assertDontSee('name="app_name"', false);

        $response->assertSee(__('install.setup_secret.label'))->assertSee(__('install.setup_secret.help'));
        $secret = $this->setupCode();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $secret);
        $response->assertDontSee($secret);
    }

    public function test_register_step_stays_closed_without_the_setup_code(): void
    {
        Setting::updateSettings(['app_install_settings_done' => 'true']);

        $this->post('/install/register', $this->administrator('first@example.com'))->assertRedirect('install/settings');
        $this->get('/install/register')->assertRedirect('install/settings');

        $this->assertSame(0, Admin::query()->count());
    }

    public function test_summary_step_stays_closed_without_the_setup_code(): void
    {
        Admin::factory()->create();

        $this->get('/install/summary')->assertRedirect('install/settings');
        $this->post('/install/summary')->assertRedirect('install/settings');
        $this->assertFileDoesNotExist($this->storage.'/installed');

        $this->unlockSetup()->assertRedirect(route('install.settings'));
        $this->get('/install/settings')->assertRedirect('install/summary');
        $this->post('/install/summary')->assertRedirect(route('admin.dashboard'));
        $this->assertFileExists($this->storage.'/installed');
    }

    public function test_settings_are_not_saved_without_the_setup_code(): void
    {
        $this->post('/install/settings', $this->validSettings())->assertSessionHasErrors('setup_secret');

        $this->assertNull(setting('app_install_settings_done'));
    }

    public function test_wrong_setup_code_is_refused_on_the_field(): void
    {
        $this->get('/install/settings');

        $this->post('/install/settings', ['setup_secret' => 'not-the-code', 'app_name' => 'Acme'])
            ->assertSessionHasErrors(['setup_secret' => __('install.setup_secret.invalid')]);

        $this->assertSame('Acme', session()->getOldInput('app_name'));
        $this->assertArrayNotHasKey('setup_secret', session()->getOldInput());
        $this->post('/install/settings', ['setup_secret' => [$this->setupCode()]])->assertSessionHasErrors('setup_secret');
        $this->get('/install/settings')->assertOk()->assertSee('name="setup_secret"', false);
    }

    public function test_setup_code_attempts_are_limited_for_each_address(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->post('/install/settings', ['setup_secret' => 'wrong-code-'.$attempt])->assertRedirect();
        }

        $this->post('/install/settings', ['setup_secret' => 'wrong-code-last'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/install/settings', ['setup_secret' => 'wrong-code-elsewhere'])->assertRedirect();
    }

    public function test_license_return_waits_for_the_setup_code_during_installation(): void
    {
        $this->get('/licensing/return')->assertRedirect('install/settings');

        $this->unlockSetup();
        $this->get('/licensing/return')->assertRedirect(route('admin.license.index'));
    }

    public function test_operator_with_the_setup_code_completes_the_installation(): void
    {
        $settings = $this->validSettings();
        $this->get('/install/settings')->assertOk()->assertSee('name="setup_secret"', false);
        $sessionId = session()->getId();

        $this->withCookie(config('session.cookie'), $sessionId)->post('/install/settings', ['setup_secret' => $this->setupCode()])->assertRedirect(route('install.settings'));
        $this->assertNotSame($sessionId, session()->getId());
        $this->assertNull(setting('app_install_settings_done'));

        $this->get('/install/settings')->assertOk()->assertDontSee('name="setup_secret"', false)->assertSee('name="app_name"', false);
        $this->post('/install/settings', $settings)->assertSessionDoesntHaveErrors()->assertRedirect(route('install.register'));
        $this->assertTrue(setting('app_install_settings_done'));
        $this->assertTrue(str_contains(File::get($this->app->environmentFilePath()), 'APP_NAME=Acme'));
        $this->get('/install/register')->assertOk();
        $this->post('/install/register', $this->administrator('owner@example.com'))->assertRedirect(route('install.summary'));
        $this->get('/install/summary')->assertOk()->assertSee('owner@example.com');
        $this->post('/install/summary')->assertRedirect(route('admin.dashboard'));

        $stored = (string) DB::table('admins')->where('email', 'owner@example.com')->value('password');
        $this->assertTrue(Hash::isHashed($stored) && Hash::check($this->administrator('owner@example.com')['password'], $stored));
        $this->assertFileExists($this->storage.'/installed');
        $this->assertFileDoesNotExist($this->secretPath());
    }

    public function test_refused_settings_ask_for_the_client_secret_again(): void
    {
        $this->unlockSetup();

        $this->from('/install/settings')->post('/install/settings', ['app_name' => 'Acme', 'client_id' => 'typed-client', 'client_secret' => 'typed-secret'])
            ->assertRedirect('/install/settings')->assertSessionHasErrors('client_id');
        $this->assertArrayNotHasKey('client_secret', session()->getOldInput());

        $page = $this->get('/install/settings')->assertOk()->assertSee('typed-client')->assertDontSee('typed-secret')->getContent();
        $this->assertMatchesRegularExpression('/<input[^>]*name="client_secret"[^>]*type="password"/', $page);
    }

    public function test_unlocked_session_resumes_at_its_current_step_with_its_message(): void
    {
        Setting::updateSettings(['app_install_settings_done' => 'true', 'app_default_locale' => 'fr_FR']);
        $this->unlockSetup()->assertRedirect(route('install.settings'));
        // A message flashed by the request before, as the license return does on a refusal.
        session()->flash('error', 'License refused');
        session()->ageFlashData();

        $this->get('/install/settings')->assertRedirect('install/register');
        $this->get('/install/register')->assertOk()->assertSee('License refused');
        $this->post('/install/settings', $this->validSettings())->assertRedirect('install/register');

        $this->assertSame('fr_FR', setting('app_default_locale'));
    }

    public function test_renewed_setup_code_is_asked_again(): void
    {
        Setting::updateSettings(['app_install_settings_done' => 'true']);
        $this->unlockSetup();
        $this->get('/install/register')->assertOk();

        File::put($this->secretPath(), bin2hex(random_bytes(16)));

        $this->get('/install/register')->assertRedirect('install/settings');
    }

    public function test_setup_code_the_server_cannot_read_is_reported_on_the_field(): void
    {
        File::ensureDirectoryExists($this->secretPath());

        $response = $this->post('/install/settings', ['setup_secret' => 'any-code']);

        $response->assertSessionHasErrors(['setup_secret' => __('install.setup_secret.unreadable')]);
        $this->assertFalse(app('installer')->unlockSetup(session()->driver(), ''));
    }

    public function test_console_shows_the_setup_code_to_the_operator(): void
    {
        $this->setupSecretCommand()->assertSuccessful();
        $this->setupSecretCommand()->expectsOutput($this->setupCode())->assertSuccessful();
    }

    public function test_console_reports_a_setup_code_it_cannot_read(): void
    {
        File::ensureDirectoryExists($this->secretPath());

        $this->setupSecretCommand()->expectsOutput(__('install.setup_secret.unreadable'))->assertFailed();
    }

    public function test_installed_instance_needs_no_setup_code(): void
    {
        File::put($this->storage.'/installed', 'version=test');

        $this->get('/forgot-password')->assertOk();
        $this->setupSecretCommand()->expectsOutput(__('install.setup_secret.already_installed'))->assertFailed();

        $this->assertFileDoesNotExist($this->secretPath());
    }

    private function setupSecretCommand(): PendingCommand
    {
        $this->assertArrayHasKey('clientxcms:install-secret', Artisan::all());

        return $this->artisan('clientxcms:install-secret');
    }

    // Saving valid settings imports the chosen translations into lang/, so the commands are replaced; the base test case restores the environment file.
    private function validSettings(): array
    {
        Artisan::spy();

        return ['app_name' => 'Acme', 'locales' => ['en_GB']];
    }

    private function unlockSetup(): TestResponse
    {
        $this->get('/install/settings');

        return $this->post('/install/settings', ['setup_secret' => $this->setupCode()]);
    }

    private function setupCode(): string
    {
        $this->assertFileExists($this->secretPath());

        return trim(File::get($this->secretPath()));
    }

    private function secretPath(): string
    {
        return $this->storage.'/setup-secret';
    }

    private function administrator(string $email): array
    {
        return ['email' => $email, 'firstname' => 'Ada', 'lastname' => 'Admin', 'password' => 'N3w-Passw0rd-Long!'];
    }
}
