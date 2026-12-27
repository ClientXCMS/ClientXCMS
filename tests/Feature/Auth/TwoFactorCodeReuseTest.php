<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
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
        $this->assertFalse($customer->twoFactorVerified());
    }

    public function test_staff_sign_in_accepts_a_totp_code_only_once(): void
    {
        $admin = Admin::factory()->create();
        $admin->twoFactorEnable($this->secret);
        $code = (new Google2FA)->getCurrentOtp($this->secret);

        $this->actingAs($admin, 'admin')->post('/'.admin_prefix().'/2fa', ['2fa' => $code])->assertSessionHasNoErrors();
        $this->assertTrue($admin->twoFactorVerified());
        $this->flushSession();

        $this->actingAs($admin, 'admin')->post('/'.admin_prefix().'/2fa', ['2fa' => $code])->assertSessionHasErrors('2fa');
        $this->assertFalse($admin->twoFactorVerified());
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

    public function test_a_code_serves_one_of_two_requests_loaded_together(): void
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

    public function test_a_code_is_checked_after_the_check_in_progress(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $customer = $this->customer();
        $code = (new Google2FA)->getCurrentOtp($this->secret);
        $lock = Cache::lock('2fa-device|'.Customer::class.'|'.$customer->id, 60);

        $this->assertTrue($lock->get());
        $this->assertFalse($customer->verifyDeviceFactor($code));
        $lock->release();
        $this->assertTrue($customer->verifyDeviceFactor($code));
    }

    public function test_the_first_code_is_accepted_after_the_second_factor_is_set_up_again(): void
    {
        $customer = $this->customer();
        $code = (new Google2FA)->getCurrentOtp($this->secret);
        $this->assertTrue($customer->verifyDeviceFactor($code));

        $customer->twoFactorDisable();
        $customer->twoFactorEnable($this->secret);

        $this->assertTrue($customer->verifyDeviceFactor($code));
    }
}
