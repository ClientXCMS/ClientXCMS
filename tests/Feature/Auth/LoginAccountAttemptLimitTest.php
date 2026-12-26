<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LoginAccountAttemptLimitTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->customer = Customer::factory()->create(['email' => 'jane@example.com', 'password' => Hash::make(self::PASSWORD)]);
    }

    public function test_api_sign_in_is_refused_after_many_failures_on_the_account_from_any_address(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->apiLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i)->assertUnprocessable();
        }

        $this->apiLoginFrom('192.0.2.200', self::PASSWORD)->assertUnprocessable()->assertJsonMissingPath('token');
        $this->assertSame(0, $this->customer->tokens()->count());
    }

    public function test_web_sign_in_is_refused_after_many_failures_on_the_account_from_any_address(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->webLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i)->assertSessionHasErrors('email');
        }

        $this->webLoginFrom('192.0.2.200', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_web_and_api_failures_count_against_one_budget_per_account(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->webLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }
        for ($i = 7; $i <= 11; $i++) {
            $this->apiLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }

        $this->apiLoginFrom('192.0.2.200', self::PASSWORD)->assertUnprocessable()->assertJsonMissingPath('token');
    }

    public function test_the_budget_ignores_the_case_of_the_address(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->apiLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i, $i % 2 ? 'JANE@example.com' : 'jane@EXAMPLE.com');
        }

        $this->apiLoginFrom('192.0.2.200', self::PASSWORD)->assertUnprocessable()->assertJsonMissingPath('token');
    }

    public function test_a_few_mistakes_do_not_block_the_right_password(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->apiLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i)->assertUnprocessable();
        }

        $this->apiLoginFrom('192.0.2.200', self::PASSWORD)->assertOk()->assertJsonStructure(['token']);
    }

    public function test_failures_on_one_account_do_not_block_another_account(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->apiLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }
        $other = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.200'])
            ->postJson('/api/client/auth/login', ['email' => $other->email, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonStructure(['token']);
    }

    public function test_api_lockout_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $this->freezeTime();

        $known = $this->apiLockoutAnswer($this->customer->email);
        $unknown = $this->apiLockoutAnswer('nobody@example.com');

        $this->assertSame(422, $known['status']);
        $this->assertStringContainsString('600', $known['message']);
        $this->assertSame($known, $unknown);
    }

    public function test_web_lockout_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $this->freezeTime();

        $known = $this->webLockoutAnswer($this->customer->email);
        $unknown = $this->webLockoutAnswer('nobody@example.com');

        $this->assertStringContainsString('600', $known['message'] ?? '');
        $this->assertSame($known, $unknown);
    }

    public function test_sign_ins_on_a_banned_account_count_against_its_budget(): void
    {
        $this->freezeTime();
        $this->customer->attachMetadata('banned', 'true');
        for ($i = 1; $i <= 10; $i++) {
            $this->apiLoginFrom("192.0.2.$i", self::PASSWORD)->assertUnprocessable();
        }

        $this->assertStringContainsString('600', $this->apiLoginFrom('192.0.2.200', self::PASSWORD)->json('errors.email.0'));
    }

    public function test_five_failures_from_one_address_block_that_address_for_a_minute(): void
    {
        $this->freezeTime();
        for ($i = 1; $i <= 5; $i++) {
            $this->webLoginFrom('192.0.2.1', 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->webLoginFrom('192.0.2.1', self::PASSWORD);
        $this->assertGuest('web');
        $this->assertSame(trans('auth.throttle', ['seconds' => 60, 'minutes' => 1]), app('session.store')->get('errors')?->first('email'));

        $this->apiLoginFrom('192.0.2.2', self::PASSWORD)->assertOk()->assertJsonStructure(['token']);
    }

    private function apiLockoutAnswer(string $email): array
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->apiLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i, $email);
        }
        $response = $this->apiLoginFrom('192.0.2.200', self::PASSWORD, $email);

        return ['status' => $response->status(), 'message' => $response->json('errors.email.0')];
    }

    private function webLockoutAnswer(string $email): array
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->webLoginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i, $email);
        }
        $response = $this->webLoginFrom('192.0.2.200', self::PASSWORD, $email);
        $outcome = [
            'status' => $response->status(),
            'location' => $response->headers->get('Location'),
            'message' => app('session.store')->get('errors')?->first('email'),
        ];
        $this->flushSession();

        return $outcome;
    }

    private function apiLoginFrom(string $ip, string $password, ?string $email = null)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/client/auth/login', ['email' => $email ?? $this->customer->email, 'password' => $password]);
    }

    private function webLoginFrom(string $ip, string $password, ?string $email = null)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $email ?? $this->customer->email, 'password' => $password]);
    }
}
