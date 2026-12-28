<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\SoftwarePasskey;
use Tests\TestCase;

class PasskeyCeremonyTest extends TestCase
{
    use RefreshDatabase;

    private string $origin;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateSettings('passkeys_enabled', 'true');
        $this->origin = config('passkeys.allowed_origins')[0];
    }

    public function test_a_customer_registers_a_passkey_then_logs_in_with_it_twice(): void
    {
        $customer = Customer::factory()->create();
        $device = SoftwarePasskey::create();
        $this->register($customer, $device);

        foreach ([1, 2] as $attempt) {
            $this->logIn($customer, $device)->assertSuccessful();
            $this->assertAuthenticatedAs($customer, 'web');
            auth('web')->logout();
        }
    }

    public function test_a_passkey_answered_with_another_key_does_not_log_in(): void
    {
        $customer = Customer::factory()->create();
        $device = SoftwarePasskey::create();
        $this->register($customer, $device);

        $this->assertFalse($this->logIn($customer, $device->withAnotherKey())->isSuccessful());
        $this->assertGuest('web');
    }

    private function register(Customer $customer, SoftwarePasskey $device): void
    {
        $this->actingAs($customer, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $options = $this->getJson(route('front.profile.passkeys.options'))->assertOk()->json('options');
        $this->postJson(route('front.profile.passkeys.store'), ['name' => 'Laptop', 'credential' => $device->register($options, $this->origin)])
            ->assertSuccessful();
        $this->assertSame(1, $customer->passkeys()->count());
        auth('web')->logout();
    }

    private function logIn(Customer $customer, SoftwarePasskey $device): TestResponse
    {
        $options = $this->getJson(route('passkey.login-options'))->assertOk()->json('options');

        return $this->postJson(route('passkey.login'), ['credential' => $device->login($options, $this->origin, $customer->getPasskeyUserHandle())]);
    }
}
