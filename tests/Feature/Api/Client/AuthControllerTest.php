<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Notification::fake();
    }

    public function test_customer_can_login_with_valid_credentials(): void
    {
        $customer = Customer::factory()->create([
            'password' => Hash::make('password123'),
        ]);

        $response = $this->postJson('/api/client/auth/login', [
            'email' => $customer->email,
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonStructure([
                'token',
                'token_type',
                'requires_2fa',
                'customer' => ['id', 'email', 'firstname', 'lastname'],
            ])
            ->assertJson([
                'requires_2fa' => false,
                'token_type' => 'Bearer',
            ]);
    }

    public function test_customer_cannot_login_with_invalid_password(): void
    {
        $customer = Customer::factory()->create();

        $response = $this->postJson('/api/client/auth/login', [
            'email' => $customer->email,
            'password' => 'wrong-password',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_customer_cannot_login_with_invalid_email(): void
    {
        $response = $this->postJson('/api/client/auth/login', [
            'email' => 'nonexistent@example.com',
            'password' => 'password',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_banned_customer_cannot_login(): void
    {
        $customer = Customer::factory()->create();
        $admin = $this->createAdminModel();
        $customer->ban('Test ban reason', false, false, $admin);

        $response = $this->postJson('/api/client/auth/login', [
            'email' => $customer->email,
            'password' => 'password',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_customer_can_register_with_valid_data(): void
    {
        $response = $this->postJson('/api/client/auth/register', [
            'email' => 'newuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'country' => 'FR',
            'address' => '123 Main St',
            'city' => 'Anytown',
            'zipcode' => '85000',
            'phone' => '0612345678',
            'region' => 'Test',
        ]);

        $response->assertStatus(202)->assertExactJson(['message' => __('auth.register.success_check_email')]);
        $this->assertDatabaseMissing('customers', ['email' => 'newuser@example.com']);
        $this->confirmRegistration('newuser@example.com');

        $this->assertDatabaseHas('customers', [
            'email' => 'newuser@example.com',
            'firstname' => 'John',
            'lastname' => 'Doe',
        ]);
    }

    public function test_customer_cannot_register_with_existing_email(): void
    {
        $existingCustomer = Customer::factory()->create([
            'email' => 'existing@example.com',
        ]);

        $response = $this->postJson('/api/client/auth/register', [
            'email' => 'existing@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'country' => 'FR',
            'address' => '123 Main St',
            'city' => 'Anytown',
            'zipcode' => '85000',
            'region' => 'Test',
        ]);

        $response->assertStatus(202)->assertExactJson(['message' => __('auth.register.success_check_email')]);
        $this->assertSame(1, Customer::where('email', 'existing@example.com')->count());
    }

    public function test_customer_cannot_register_when_registration_disabled(): void
    {
        Setting::updateSettings('allow_registration', false);

        $response = $this->postJson('/api/client/auth/register', [
            'email' => 'newuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'country' => 'FR',
        ]);

        $response->assertForbidden();
    }

    public function test_customer_can_request_password_reset(): void
    {
        $customer = Customer::factory()->create();

        $response = $this->postJson('/api/client/auth/forgot-password', [
            'email' => $customer->email,
        ]);

        $response->assertOk()
            ->assertJson([
                'message' => __('auth.forgot.success'),
            ]);
    }

    public function test_password_reset_returns_success_for_nonexistent_email(): void
    {
        // Should return success to prevent email enumeration
        $response = $this->postJson('/api/client/auth/forgot-password', [
            'email' => 'nonexistent@example.com',
        ]);

        $response->assertOk()
            ->assertJson([
                'message' => __('auth.forgot.success'),
            ]);
    }

    public function test_customer_can_reset_password_with_valid_token(): void
    {
        $customer = Customer::factory()->create();
        $token = Password::createToken($customer);

        $response = $this->postJson('/api/client/auth/reset-password', [
            'token' => $token,
            'email' => $customer->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

        $response->assertOk()
            ->assertJson([
                'message' => __('auth.reset.success'),
            ]);

        // Verify new password works
        $this->assertTrue(Hash::check('NewPassword123!', $customer->fresh()->password));
    }

    public function test_customer_cannot_reset_password_with_invalid_token(): void
    {
        $customer = Customer::factory()->create();

        $response = $this->postJson('/api/client/auth/reset-password', [
            'token' => 'invalid-token',
            'email' => $customer->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_customer_cannot_reset_password_when_disabled(): void
    {
        Setting::updateSettings('allow_reset_password', false);
        $customer = Customer::factory()->create();

        $response = $this->postJson('/api/client/auth/forgot-password', [
            'email' => $customer->email,
        ]);

        $response->assertForbidden();
    }

    public function test_customer_can_logout(): void
    {
        $customer = Customer::factory()->create();
        $token = $customer->createToken('client-api', ['*']);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token->plainTextToken,
            'Accept' => 'application/json',
        ])->postJson('/api/client/auth/logout');

        $response->assertOk()
            ->assertJson([
                'message' => __('auth.logout.success'),
            ]);

        // Verify token is revoked
        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $token->accessToken->id,
        ]);
    }

    public function test_verify2fa_accepts_a_recovery_code(): void
    {
        // A1 of the API client 2fa audit. validate size:6 used to reject
        // every recovery code outright (recovery format is 26 chars), so
        // any user who lost their authenticator device was permanently
        // locked out of the API. Fix: route through verifyDeviceFactor()
        // which handles TOTP + recovery uniformly.
        $customer = Customer::factory()->create();
        $customer->twoFactorEnable('JBSWY3DPEHPK3PXP');
        $recovery = $customer->fresh()->twoFactorRecoveryCodes()[0];
        $pendingToken = $customer->createToken('2fa-pending', ['2fa:pending']);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$pendingToken->plainTextToken,
            'Accept' => 'application/json',
        ])->postJson('/api/client/auth/2fa/verify', ['code' => $recovery]);

        $response->assertOk();
        $response->assertJsonStructure(['token', 'token_type']);
    }

    public function test_verify2fa_accepts_current_totp_code(): void
    {
        $customer = Customer::factory()->create();
        $customer->twoFactorEnable('JBSWY3DPEHPK3PXP');
        $code = (new \PragmaRX\Google2FA\Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');
        $pendingToken = $customer->createToken('2fa-pending', ['2fa:pending']);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$pendingToken->plainTextToken,
            'Accept' => 'application/json',
        ])->postJson('/api/client/auth/2fa/verify', ['code' => $code]);

        $response->assertOk();
    }

    public function test_verify2fa_rejects_an_invalid_code(): void
    {
        $customer = Customer::factory()->create();
        $customer->twoFactorEnable('JBSWY3DPEHPK3PXP');
        $pendingToken = $customer->createToken('2fa-pending', ['2fa:pending']);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$pendingToken->plainTextToken,
            'Accept' => 'application/json',
        ])->postJson('/api/client/auth/2fa/verify', ['code' => '999999']);

        $response->assertStatus(422);
    }

    public function test_pending_2fa_token_cannot_access_protected_client_resources(): void
    {
        $customer = Customer::factory()->create();
        $pendingToken = $customer->createToken('2fa-pending', ['2fa:pending']);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$pendingToken->plainTextToken,
            'Accept' => 'application/json',
        ])->getJson('/api/client/profile');

        $response->assertForbidden();
    }

    private function registrationPayload(string $email): array
    {
        return [
            'email' => $email, 'password' => 'Password123!', 'password_confirmation' => 'Password123!', 'firstname' => 'John',
            'lastname' => 'Doe', 'country' => 'FR', 'address' => '123 Main St', 'city' => 'Anytown', 'zipcode' => '85000',
            'phone' => '0612345678', 'region' => 'Test',
        ];
    }

    public function test_customer_registration_refuses_a_banned_domain_behind_a_quoted_local_part(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        $this->postJson('/api/client/auth/register', $this->registrationPayload('"a@b"@banned.example'))->assertForbidden();

        $this->assertFalse(Customer::where('email', '"a@b"@banned.example')->exists());
    }

    public function test_customer_can_register_with_a_quoted_local_part_on_an_allowed_domain(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        $this->postJson('/api/client/auth/register', $this->registrationPayload('"a@b"@allowed.example'))->assertStatus(202);
        $this->confirmRegistration('"a@b"@allowed.example');

        $this->assertTrue(Customer::where('email', '"a@b"@allowed.example')->exists());
    }

    public function test_customer_registration_rejects_an_email_domain_that_is_not_a_host_name(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        foreach (['a@(x)banned.example', 'a@[banned.example]'] as $email) {
            $this->postJson('/api/client/auth/register', $this->registrationPayload($email))->assertJsonValidationErrors('email');

            $this->assertFalse(Customer::where('email', $email)->exists());
        }
    }

    public function test_customer_can_register_with_an_address_literal_domain(): void
    {
        $this->postJson('/api/client/auth/register', $this->registrationPayload('a@[192.0.2.1]'))->assertStatus(202);
        $this->confirmRegistration('a@[192.0.2.1]');

        $this->assertTrue(Customer::where('email', 'a@[192.0.2.1]')->exists());
    }
}
