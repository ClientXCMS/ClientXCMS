<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Providers\SettingServiceProvider;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ApiRegistrationSettingTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'N3w-Passw0rd-Long!';

    private const LINK_MAIL = 'App\Mail\Auth\ConfirmRegistrationEmail';

    private const MIGRATION = 'migrations/2026_12_10_000004_open_api_registration_where_already_used.php';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Notification::fake();
        Customer::factory()->create(['email' => 'known@example.com', 'phone' => null]);
    }

    public function test_api_sign_up_is_closed_on_a_fresh_install(): void
    {
        $this->app->instance('settings', new SettingsService);
        (new SettingServiceProvider($this->app))->boot();
        setting()->set('api_client_enabled', true);

        $this->postJson(route('api.client.auth.register'), $this->registration('new@example.com'))
            ->assertForbidden()
            ->assertExactJson(['error' => __('auth.register.error_api_registration_disabled')]);

        $this->assertSame(0, DB::table('pending_registrations')->count());
        Notification::assertNothingSent();
    }

    public function test_api_sign_up_stays_closed_when_the_setting_is_missing(): void
    {
        DB::table('settings')->where('name', 'allow_api_registration')->delete();
        $this->app->instance('settings', new SettingsService);
        setting()->set('api_client_enabled', true);

        $this->postJson(route('api.client.auth.register'), $this->registration('new@example.com'))
            ->assertForbidden()
            ->assertExactJson(['error' => __('auth.register.error_api_registration_disabled')]);
    }

    public function test_closed_api_sign_up_answers_the_same_for_any_email(): void
    {
        setting()->set('allow_api_registration', false);

        $unknown = $this->postJson(route('api.client.auth.register'), $this->registration('nobody@example.com'));
        $known = $this->postJson(route('api.client.auth.register'), $this->registration('known@example.com'));
        $incomplete = $this->postJson(route('api.client.auth.register'), ['firstname' => ''] + $this->registration('known@example.com'));

        $unknown->assertForbidden();
        $this->assertSame([$unknown->status(), $unknown->json()], [$known->status(), $known->json()]);
        $this->assertSame([$unknown->status(), $unknown->json()], [$incomplete->status(), $incomplete->json()]);
        Notification::assertNothingSent();
    }

    public function test_open_api_sign_up_sends_the_confirmation_link(): void
    {
        setting()->set('allow_api_registration', true);

        $this->postJson(route('api.client.auth.register'), $this->registration('new@example.com'))
            ->assertStatus(202);

        Notification::assertSentOnDemandTimes(self::LINK_MAIL, 1);
    }

    public function test_web_sign_up_stays_open_when_api_sign_up_is_closed(): void
    {
        setting()->set('allow_api_registration', false);

        $this->post('/register', $this->registration('new@example.com'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('success', __('auth.register.success_check_email'));

        Notification::assertSentOnDemandTimes(self::LINK_MAIL, 1);
    }

    public function test_closed_sign_up_still_wins_over_open_api_sign_up(): void
    {
        setting()->set(['allow_registration' => false, 'allow_api_registration' => true]);

        $this->postJson(route('api.client.auth.register'), $this->registration('new@example.com'))
            ->assertForbidden()
            ->assertExactJson(['error' => __('auth.register.error_registration_disabled')]);
    }

    public function test_upgrade_keeps_api_sign_up_open_where_the_client_api_and_sign_up_were_open(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $this->storeSettings(['api_client_enabled' => 'true', 'allow_registration' => 'true']);

        $this->runMigration();

        $this->assertSame('true', $this->stored('allow_api_registration'));
    }

    public function test_upgrade_keeps_api_sign_up_open_when_sign_up_was_never_closed(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $this->storeSettings(['api_client_enabled' => 'true']);

        $this->runMigration();

        $this->assertSame('true', $this->stored('allow_api_registration'));
    }

    public function test_upgrade_closes_api_sign_up_where_the_client_api_was_off(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $this->storeSettings(['api_client_enabled' => 'false', 'allow_registration' => 'true']);

        $this->runMigration();

        $this->assertSame('false', $this->stored('allow_api_registration'));
    }

    public function test_upgrade_closes_api_sign_up_where_the_client_api_was_stored_as_zero(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $this->storeSettings(['api_client_enabled' => '0', 'allow_registration' => 'true']);

        $this->runMigration();

        $this->assertSame('false', $this->stored('allow_api_registration'));
    }

    public function test_upgrade_closes_api_sign_up_where_sign_up_was_closed(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $this->storeSettings(['api_client_enabled' => 'true', 'allow_registration' => 'false']);

        $this->runMigration();

        $this->assertSame('false', $this->stored('allow_api_registration'));
    }

    public function test_upgrade_leaves_an_existing_choice_alone_and_rolls_back(): void
    {
        $this->assertFileExists(database_path(self::MIGRATION));
        $this->storeSettings(['api_client_enabled' => 'true', 'allow_registration' => 'true', 'allow_api_registration' => 'false']);
        $migration = require database_path(self::MIGRATION);

        $this->assertNull(rescue(fn () => $migration->up(), fn (\Throwable $e) => $e->getMessage(), false));
        $this->assertSame('false', $this->stored('allow_api_registration'));

        $migration->down();
        $this->assertNull($this->stored('allow_api_registration'));
    }

    private function storeSettings(array $values): void
    {
        DB::table('settings')->whereIn('name', ['api_client_enabled', 'allow_registration', 'allow_api_registration'])->delete();
        foreach ($values as $name => $value) {
            Setting::create(['name' => $name, 'value' => $value]);
        }
    }

    private function runMigration(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    private function stored(string $name): ?string
    {
        return DB::table('settings')->where('name', $name)->value('value');
    }

    private function registration(string $email): array
    {
        return [
            'firstname' => 'Jane', 'lastname' => 'Doe', 'address' => '1 rue de test', 'city' => 'Lille',
            'zipcode' => '59100', 'region' => 'Nord', 'country' => 'FR', 'email' => $email,
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ];
    }
}
