<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorCodeReuseTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->secret = (new Google2FA)->generateSecretKey();
    }

    public function test_api_sign_in_accepts_a_totp_code_only_once(): void
    {
        $customer = $this->customer();
        $code = (new Google2FA)->getCurrentOtp($this->secret);

        $this->apiVerify($this->apiPendingToken($customer), $code)->assertOk()->assertJsonStructure(['token']);

        $this->apiVerify($this->apiPendingToken($customer), $code)->assertUnprocessable()->assertJsonMissingPath('token');
    }

    public function test_web_sign_in_accepts_a_totp_code_only_once(): void
    {
        $customer = $this->customer();
        $code = (new Google2FA)->getCurrentOtp($this->secret);

        $this->actingAs($customer, 'web')->post('/2fa', ['2fa' => $code])->assertRedirect('/client');
        $this->flushSession();

        $this->actingAs($customer, 'web')->post('/2fa', ['2fa' => $code])->assertSessionHasErrors('2fa');
        $this->assertFalse(session()->get('2fa_verified_web', false));
    }

    public function test_staff_sign_in_accepts_a_totp_code_only_once(): void
    {
        $admin = Admin::factory()->create();
        $admin->twoFactorEnable($this->secret);
        $code = (new Google2FA)->getCurrentOtp($this->secret);

        $this->actingAs($admin, 'admin')->post('/'.admin_prefix().'/2fa', ['2fa' => $code])->assertSessionHasNoErrors();
        $this->assertSame($admin->id, session()->get('2fa_verified_admin'));
        $this->flushSession();

        $this->actingAs($admin, 'admin')->post('/'.admin_prefix().'/2fa', ['2fa' => $code])->assertSessionHasErrors('2fa');
        $this->assertFalse(session()->get('2fa_verified_admin', false));
    }

    public function test_a_used_code_does_not_block_another_account_with_the_same_code(): void
    {
        $first = $this->customer();
        $second = $this->customer();
        $code = (new Google2FA)->getCurrentOtp($this->secret);

        $this->apiVerify($this->apiPendingToken($first), $code)->assertOk();

        $this->apiVerify($this->apiPendingToken($second), $code)->assertOk()->assertJsonStructure(['token']);
    }

    private function customer(): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->twoFactorEnable($this->secret);

        return $customer;
    }

    private function apiPendingToken(Customer $customer): string
    {
        return $this->postJson('/api/client/auth/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertOk()->assertJson(['requires_2fa' => true])->json('token');
    }

    private function apiVerify(string $token, string $code)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/client/auth/2fa/verify', ['code' => $code]);
    }

    // Two requests sent together each load the account before the other one stores the code.
    public function test_two_requests_loaded_together_cannot_both_use_one_code(): void
    {
        $customer = $this->customer();
        $first = Customer::find($customer->id);
        $second = Customer::find($customer->id);
        $first->getMetadata('2fa_totp_last_step');
        $second->getMetadata('2fa_totp_last_step');
        $code = (new Google2FA)->getCurrentOtp($this->secret);

        $this->assertTrue($first->verifyDeviceFactor($code));
        $this->assertFalse($second->verifyDeviceFactor($code));

        $recovery = Customer::find($customer->id)->twoFactorRecoveryCodes()[0];
        $third = Customer::find($customer->id);
        $third->twoFactorRecoveryCodes();
        $this->assertTrue(Customer::find($customer->id)->verifyDeviceFactor($recovery));
        $this->assertFalse($third->verifyDeviceFactor($recovery));
    }
}
