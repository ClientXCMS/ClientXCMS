<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ApiLoginActionLogTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
    }

    public function test_api_sign_in_is_recorded_in_the_action_log(): void
    {
        $this->login(self::PASSWORD)->assertOk()->assertJsonStructure(['token']);

        $this->assertSame(1, $this->logCount(ActionLog::NEW_LOGIN));
        $this->assertSame(0, $this->logCount(ActionLog::FAILED_LOGIN));
        $this->assertNotNull($this->customer->fresh()->last_login);
    }

    public function test_api_wrong_password_on_an_existing_account_is_recorded_in_the_action_log(): void
    {
        $this->login('Wrong-Passw0rd!')->assertUnprocessable();

        $this->assertSame(1, $this->logCount(ActionLog::FAILED_LOGIN));
        $this->assertSame(0, $this->logCount(ActionLog::NEW_LOGIN));
    }

    public function test_api_sign_in_with_a_second_factor_is_recorded_once_the_code_is_accepted(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $this->customer->twoFactorEnable($secret);

        $pending = $this->login(self::PASSWORD)->assertOk()->assertJson(['requires_2fa' => true])->json('token');
        $this->assertSame(0, $this->logCount(ActionLog::NEW_LOGIN));

        $this->verify($pending, (new Google2FA)->getCurrentOtp($secret))->assertOk()->assertJsonStructure(['token']);
        $this->assertSame(1, $this->logCount(ActionLog::NEW_LOGIN));
    }

    public function test_api_wrong_second_factor_code_is_recorded_in_the_action_log(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $this->customer->twoFactorEnable($secret);
        $wrong = collect(['000000', '111111', '222222'])->first(fn ($code) => ! (new Google2FA)->verifyKey($secret, $code));

        $pending = $this->login(self::PASSWORD)->assertOk()->json('token');
        $this->verify($pending, $wrong)->assertUnprocessable();

        $this->assertSame(1, $this->logCount(ActionLog::FAILED_LOGIN));
        $this->assertSame(0, $this->logCount(ActionLog::NEW_LOGIN));
    }

    public function test_web_wrong_password_on_an_existing_account_is_recorded_in_the_action_log(): void
    {
        $this->post('/login', ['email' => $this->customer->email, 'password' => 'Wrong-Passw0rd!'])->assertSessionHasErrors('email');

        $this->assertGreaterThanOrEqual(1, $this->logCount(ActionLog::FAILED_LOGIN));
    }

    private function login(string $password)
    {
        return $this->postJson('/api/client/auth/login', ['email' => $this->customer->email, 'password' => $password]);
    }

    private function verify(string $token, string $code)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/client/auth/2fa/verify', ['code' => $code]);
    }

    private function logCount(string $action): int
    {
        return ActionLog::where('action', $action)->where('model', Customer::class)->where('model_id', $this->customer->id)->count();
    }
}
