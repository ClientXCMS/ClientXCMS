<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorSignInRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private const BUDGET = 6;

    private string $secret;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->secret = (new Google2FA)->generateSecretKey();
        $this->customer = $this->customerWith2fa();
    }

    public function test_web_mistakes_count_against_the_api_sign_in_budget(): void
    {
        $pending = $this->apiPendingToken($this->customer);
        $this->spendWebAttempts(self::BUDGET);

        $this->apiVerify($pending, $this->rightCode())->assertStatus(429)->assertJsonMissingPath('token');
    }

    public function test_api_mistakes_count_against_the_web_sign_in_budget(): void
    {
        $pending = $this->apiPendingToken($this->customer);
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->apiVerify($pending, $this->wrongCode())->assertUnprocessable();
        }

        $this->actingAs($this->customer, 'web')->post('/2fa', ['2fa' => $this->rightCode()])->assertStatus(429);
    }

    public function test_profile_code_mistakes_count_against_the_sign_in_budget(): void
    {
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->actingAs($this->customer, 'web')->withSession(['2fa_verified_web' => $this->customer->id])
                ->post(route('front.profile.password'), ['currentpassword' => self::PASSWORD, '2fa' => $this->wrongCode(), 'password' => 'Changed-Passw0rd-2026!', 'password_confirmation' => 'Changed-Passw0rd-2026!']);
        }
        $this->flushSession();

        $this->actingAs($this->customer, 'web')->post('/2fa', ['2fa' => $this->rightCode()])->assertStatus(429);
    }

    public function test_a_spent_budget_does_not_block_another_account(): void
    {
        $this->spendWebAttempts(self::BUDGET);
        $other = $this->customerWith2fa();

        $this->apiVerify($this->apiPendingToken($other), $this->rightCode())->assertOk()->assertJsonStructure(['token']);
    }

    public function test_the_right_code_signs_in_after_a_few_mistakes(): void
    {
        $this->spendWebAttempts(2);

        $this->actingAs($this->customer, 'web')->post('/2fa', ['2fa' => $this->rightCode()])->assertRedirect('/client');
    }

    private function customerWith2fa(): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->twoFactorEnable($this->secret);

        return $customer;
    }

    private function spendWebAttempts(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->actingAs($this->customer, 'web')->post('/2fa', ['2fa' => $this->wrongCode()])->assertSessionHasErrors('2fa');
        }
        $this->flushSession();
        $this->app['auth']->forgetGuards();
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

    private function rightCode(): string
    {
        return (new Google2FA)->getCurrentOtp($this->secret);
    }

    private function wrongCode(): string
    {
        foreach (['000000', '111111', '222222', '333333'] as $candidate) {
            if (! (new Google2FA)->verifyKey($this->secret, $candidate)) {
                return $candidate;
            }
        }
        $this->fail('no wrong code found');
    }
}
