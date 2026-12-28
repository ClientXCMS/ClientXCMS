<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use App\Services\Account\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ApiAccountDeletionSecondFactorTest extends TestCase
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

    public function test_an_account_with_two_factor_is_not_deleted_on_the_password_alone(): void
    {
        $customer = $this->customer(withTwoFactor: true);
        $this->mock(AccountDeletionService::class)->shouldReceive('delete')->never();

        $this->apiAs($customer)->deleteJson('/api/client/profile', ['password' => self::PASSWORD])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_an_account_with_two_factor_is_not_deleted_with_a_wrong_code(): void
    {
        $customer = $this->customer(withTwoFactor: true);
        $this->mock(AccountDeletionService::class)->shouldReceive('delete')->never();

        $this->apiAs($customer)->deleteJson('/api/client/profile', ['password' => self::PASSWORD, 'code' => $this->wrongCode()])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_an_account_with_two_factor_is_deleted_with_its_password_and_a_fresh_code(): void
    {
        $customer = $this->customer(withTwoFactor: true);
        $this->mock(AccountDeletionService::class)->shouldReceive('delete')->once();

        $this->apiAs($customer)->deleteJson('/api/client/profile', ['password' => self::PASSWORD, 'code' => (new Google2FA)->getCurrentOtp($this->secret)])
            ->assertOk()->assertJsonPath('message', __('client.profile.delete.success'));
    }

    public function test_an_account_without_two_factor_is_still_deleted_on_its_password(): void
    {
        $customer = $this->customer(withTwoFactor: false);
        $this->mock(AccountDeletionService::class)->shouldReceive('delete')->once();

        $this->apiAs($customer)->deleteJson('/api/client/profile', ['password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('message', __('client.profile.delete.success'));
    }

    private function customer(bool $withTwoFactor): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        if ($withTwoFactor) {
            $customer->twoFactorEnable($this->secret);
        }

        return $customer;
    }

    private function apiAs(Customer $customer)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$customer->createToken('client-api', ['client-api'])->plainTextToken]);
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
