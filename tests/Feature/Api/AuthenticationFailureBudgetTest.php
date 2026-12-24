<?php

namespace Tests\Feature\Api;

use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AuthenticationFailureBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET = 60;

    private const ADDRESS = '192.0.2.10';

    public function test_failed_authentications_of_one_address_share_a_budget_over_both_apis(): void
    {
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->refuse($i % 2 ? '/api/application/health' : '/api/client/services');
        }

        $this->withUnknownKey('/api/application/health', self::ADDRESS)->assertTooManyRequests()->assertHeader('Retry-After')->assertJsonStructure(['message']);
        $this->withUnknownKey('/api/client/services', self::ADDRESS)->assertTooManyRequests();
        $this->withUnknownKey('/api/application/health', '192.0.2.11')->assertUnauthorized();
    }

    public function test_a_valid_key_and_a_public_route_keep_their_budget_after_failures_from_the_same_address(): void
    {
        Route::middleware('api')->get('/authentication-failure/public', fn () => response()->json(['ok' => true]));
        $key = Admin::factory()->create()->createToken('key', ['health'])->plainTextToken;
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->refuse('/api/application/health');
        }
        $this->withUnknownKey('/api/application/health', self::ADDRESS)->assertTooManyRequests();

        $this->send('/api/application/health', self::ADDRESS, $key)->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
        $this->send('/authentication-failure/public', self::ADDRESS, null)->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    }

    public function test_a_refusal_that_is_not_an_authentication_failure_is_not_counted(): void
    {
        $key = Admin::factory()->create()->createToken('key', ['health'])->plainTextToken;
        for ($i = 0; $i < 5; $i++) {
            $this->send('/api/application/customers', self::ADDRESS, $key)->assertForbidden();
        }

        $this->withUnknownKey('/api/application/health', self::ADDRESS)->assertUnauthorized()->assertHeader('X-RateLimit-Remaining', self::BUDGET - 1);
    }

    private function refuse(string $uri): void
    {
        $this->withUnknownKey($uri, self::ADDRESS)->assertUnauthorized();
    }

    private function withUnknownKey(string $uri, string $address): TestResponse
    {
        return $this->send($uri, $address, 'unknown');
    }

    private function send(string $uri, string $address, ?string $key): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $address])->getJson($uri, $key ? ['Authorization' => 'Bearer '.$key] : []);
    }
}
