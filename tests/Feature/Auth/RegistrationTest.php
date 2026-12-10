<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Services\SettingsService;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_new_users_can_register(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);

        $response->assertRedirect(route('login'));
        $this->confirmRegistration('test@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));
        $this->assertTrue(Customer::where('email', 'test@example.com')->first()->hasVerifiedEmail());
    }

    public function test_show_register_form(): void
    {
        // $this->migrateExtension('socialauth');
        $response = $this->get('/register');
        $response->assertOk();
    }

    public function test_new_users_cannot_register_because_zipcode(): void
    {
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => 'Test User',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertSessionHasErrors(['zipcode']);
        $this->assertGuest();
    }

    public function test_new_users_can_register_because_tos_accepted(): void
    {
        $this->seed(EmailTemplateSeeder::class);

        app(SettingsService::class)->set('register_toslink', 'https://example.com/tos');
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'accept_tos' => 'on',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertRedirect(route('login'));
        $this->confirmRegistration('test@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));
        $this->assertTrue(Customer::where('email', 'test@example.com')->first()->hasVerifiedEmail());
    }

    public function test_new_users_cannot_register_because_tos_not_accepted(): void
    {
        Setting::updateSettings(['register_toslink' => 'https://example.com/tos']);
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertSessionHasErrors(['accept_tos']);
        $this->assertGuest();
    }

    public function test_new_users_can_register_after_deleted_account()
    {
        $customer = Customer::create([
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0323456789',
            'password' => 'ValidPassword123',
        ]);
        $customer->delete();
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'admin@admin.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertRedirect(route('login'));
        $this->confirmRegistration('admin@admin.com')->assertSessionHas('success', __('auth.register.confirm_done'));
        $this->assertTrue(Customer::where('email', 'admin@admin.com')->first()->hasVerifiedEmail());
    }

    public function test_register_with_banned_email()
    {
        Setting::updateSettings(['banned_emails' => 'banned@clientxcms.com']);
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'banned@clientxcms.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertSessionHas('error');
    }

    public function test_register_with_banned_email_and_banned_domains()
    {

        Setting::updateSettings(['banned_emails' => 'banned@clientxcms.com,clientxcms.com']);
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'banned@clientxcms.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertSessionHas('error');
    }

    public function test_register_with_auto_confirmation()
    {
        Setting::updateSettings(['auto_confirm_registration' => 'true']);

        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertRedirect(route('login'));
        $this->confirmRegistration('test@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));
        $this->assertTrue(Customer::where('email', 'test@example.com')->first()->hasVerifiedEmail());
    }

    public function test_register_with_plus_in_email()
    {
        Setting::updateSettings(['allow_plus_in_email' => 'false']);
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test+1@clientxcms.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertSessionHasErrors(['email']);
        $this->assertGuest();
    }

    public function test_register_with_plus_in_email_allowed()
    {
        Setting::updateSettings(['allow_plus_in_email' => 'true']);
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test+1@clientxcms.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertRedirect(route('login'));
        $this->confirmRegistration('test+1@clientxcms.com')->assertSessionHas('success', __('auth.register.confirm_done'));
        $this->assertTrue(Customer::where('email', 'test+1@clientxcms.com')->first()->hasVerifiedEmail());
    }

    public function test_register_with_xss_in_name()
    {
        $response = $this->post('/register', [
            'firstname' => '<script>alert("xss")</script>',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertSessionHasErrors(['firstname']);
        $this->assertGuest();
    }

    public function test_register_with_xss_in_address()
    {
        $response = $this->post('/register', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => '<script>alert("xss")</script>',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertSessionHasErrors(['address']);
        $this->assertGuest();
    }

    public function test_register_save_origin_url_metadata()
    {
        $response = $this->post('/register?redirect=https://example.com', [
            'firstname' => 'Test User',
            'lastname' => 'Test User',
            'zipcode' => '59100',
            'region' => 'Test User',
            'country' => 'FR',
            'email' => 'test@example.com',
            'address' => 'test',
            'city' => 'test',
            'phone' => '0176010380',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]);
        $response->assertRedirect(route('login'));
        $this->confirmRegistration('test@example.com')->assertSessionHas('success', __('auth.register.confirm_done'));
        $this->assertTrue(Customer::where('email', 'test@example.com')->first()->hasVerifiedEmail());
        $this->assertDatabaseHas('metadata', [
            'key' => 'origin_url',
            'value' => 'https://example.com',
        ]);
    }

    private function registrationPayload(string $email): array
    {
        return [
            'firstname' => 'Test User', 'lastname' => 'Test User', 'zipcode' => '59100', 'region' => 'Test User', 'country' => 'FR',
            'email' => $email, 'address' => 'test', 'city' => 'test', 'phone' => '0176010380',
            'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123',
        ];
    }

    public function test_register_refuses_a_banned_domain_behind_a_quoted_local_part(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        $this->post('/register', $this->registrationPayload('"a@b"@banned.example'))->assertSessionHas('error');

        $this->assertFalse(Customer::where('email', '"a@b"@banned.example')->exists());
    }

    public function test_register_accepts_a_quoted_local_part_on_an_allowed_domain(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        $this->post('/register', $this->registrationPayload('"a@b"@allowed.example'))->assertSessionMissing('error');

        $this->confirmRegistration('"a@b"@allowed.example');
        $this->assertTrue(Customer::where('email', '"a@b"@allowed.example')->exists());
    }

    public function test_register_rejects_an_email_domain_that_is_not_a_host_name(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        foreach (['a@(x)banned.example', 'a@[banned.example]'] as $email) {
            $this->post('/register', $this->registrationPayload($email))->assertSessionHasErrors('email');

            $this->assertFalse(Customer::where('email', $email)->exists());
        }
    }

    public function test_register_accepts_an_address_literal_domain(): void
    {
        $this->post('/register', $this->registrationPayload('a@[192.0.2.1]'))->assertSessionHasNoErrors();

        $this->confirmRegistration('a@[192.0.2.1]');
        $this->assertTrue(Customer::where('email', 'a@[192.0.2.1]')->exists());
    }
}
