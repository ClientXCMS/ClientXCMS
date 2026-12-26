<?php

namespace Tests\Feature\Admin\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminLoginAccountAttemptLimitTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->admin = Admin::factory()->create(['email' => 'staff@example.com', 'password' => Hash::make(self::PASSWORD)]);
    }

    public function test_staff_sign_in_is_refused_after_many_failures_on_the_account_from_any_address(): void
    {
        $this->failManyTimes();

        $this->loginFrom('192.0.2.200', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest('admin');
    }

    public function test_the_refusal_gives_the_waiting_time_of_the_account_budget(): void
    {
        $this->freezeTime();
        $this->failManyTimes();

        $this->loginFrom('192.0.2.200', self::PASSWORD);

        $this->assertStringContainsString('600', $this->errorMessage());
    }

    public function test_a_few_mistakes_do_not_block_the_right_password(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->loginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }

        $this->loginFrom('192.0.2.200', self::PASSWORD);
        $this->assertAuthenticated('admin');
    }

    public function test_a_successful_sign_in_resets_the_account_budget(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->loginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }
        $this->loginFrom('192.0.2.100', self::PASSWORD);
        $this->assertAuthenticated('admin');
        auth('admin')->logout();

        for ($i = 11; $i <= 19; $i++) {
            $this->loginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }
        $this->loginFrom('192.0.2.200', self::PASSWORD);
        $this->assertAuthenticated('admin');
    }

    public function test_the_budget_ignores_the_case_of_the_address(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->loginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i, $i % 2 ? 'STAFF@example.com' : 'staff@EXAMPLE.com');
        }

        $this->loginFrom('192.0.2.200', self::PASSWORD);
        $this->assertGuest('admin');
    }

    public function test_failures_on_one_staff_account_do_not_block_another_staff_account(): void
    {
        $this->failManyTimes();
        $other = Admin::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        $this->loginFrom('192.0.2.200', self::PASSWORD, $other->email);
        $this->assertAuthenticated('admin');
    }

    public function test_customer_sign_in_failures_do_not_count_against_the_staff_budget(): void
    {
        Customer::factory()->create(['email' => $this->admin->email, 'password' => Hash::make('Customer-Passw0rd!')]);
        for ($i = 1; $i <= 11; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.$i"])
                ->post('/login', ['email' => $this->admin->email, 'password' => 'Wrong-Passw0rd-'.$i]);
        }

        $this->loginFrom('192.0.2.200', self::PASSWORD);
        $this->assertAuthenticated('admin');
    }

    public function test_lockout_answers_the_same_whether_the_email_has_a_staff_account_or_not(): void
    {
        $this->freezeTime();

        $known = $this->lockoutAnswer($this->admin->email);
        $unknown = $this->lockoutAnswer('nobody@example.com');

        $this->assertStringContainsString('600', $known['message']);
        $this->assertSame($known, $unknown);
    }

    public function test_reaching_the_account_budget_dispatches_one_lockout_event(): void
    {
        Event::fake([Lockout::class]);
        for ($i = 1; $i <= 10; $i++) {
            $this->loginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }
        Event::assertNotDispatched(Lockout::class);

        $this->loginFrom('192.0.2.200', self::PASSWORD);

        Event::assertDispatchedTimes(Lockout::class, 1);
    }

    public function test_five_failures_from_one_address_block_that_address_for_a_minute(): void
    {
        $this->freezeTime();
        for ($i = 1; $i <= 5; $i++) {
            $this->loginFrom('192.0.2.1', 'Wrong-Passw0rd-'.$i);
        }

        $this->loginFrom('192.0.2.1', self::PASSWORD);
        $this->assertGuest('admin');
        $this->assertSame(trans('auth.throttle', ['seconds' => 60, 'minutes' => 1]), $this->errorMessage());

        $this->loginFrom('192.0.2.2', self::PASSWORD);
        $this->assertAuthenticated('admin');
    }

    public function test_customer_failures_from_one_address_do_not_block_the_staff_sign_in_from_it(): void
    {
        Customer::factory()->create(['email' => $this->admin->email, 'password' => Hash::make('Customer-Passw0rd!')]);
        for ($i = 1; $i <= 5; $i++) {
            $this->customerLoginFrom('192.0.2.1', 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->loginFrom('192.0.2.1', self::PASSWORD);

        $this->assertAuthenticated('admin');
    }

    public function test_staff_failures_from_one_address_do_not_block_the_customer_sign_in_from_it(): void
    {
        Customer::factory()->create(['email' => $this->admin->email, 'password' => Hash::make('Customer-Passw0rd!')]);
        for ($i = 1; $i <= 5; $i++) {
            $this->loginFrom('192.0.2.1', 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->customerLoginFrom('192.0.2.1', 'Customer-Passw0rd!');

        $this->assertAuthenticated('web');
    }

    public function test_a_staff_sign_in_keeps_the_customer_failures_of_the_same_address(): void
    {
        $this->freezeTime();
        Customer::factory()->create(['email' => $this->admin->email, 'password' => Hash::make('Customer-Passw0rd!')]);
        for ($i = 1; $i <= 4; $i++) {
            $this->customerLoginFrom('192.0.2.1', 'Wrong-Passw0rd-'.$i);
        }
        $this->loginFrom('192.0.2.1', self::PASSWORD);
        $this->assertAuthenticated('admin');
        $this->customerLoginFrom('192.0.2.1', 'Wrong-Passw0rd-5');
        $this->flushSession();

        $this->customerLoginFrom('192.0.2.1', 'Customer-Passw0rd!');

        $this->assertGuest('web');
        $this->assertSame(trans('auth.throttle', ['seconds' => 60, 'minutes' => 1]), $this->errorMessage());
    }

    public function test_a_wrong_staff_password_dispatches_one_failed_event(): void
    {
        Event::fake([Failed::class]);

        $this->loginFrom('192.0.2.1', 'Wrong-Passw0rd-1');

        Event::assertDispatchedTimes(Failed::class, 1);
        Event::assertDispatched(Failed::class, fn (Failed $event) => $event->guard === 'admin' && $event->user->is($this->admin));
    }

    private function failManyTimes(?string $email = null): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $this->loginFrom("192.0.2.$i", 'Wrong-Passw0rd-'.$i, $email);
        }
    }

    private function lockoutAnswer(string $email): array
    {
        $this->failManyTimes($email);
        $response = $this->loginFrom('192.0.2.200', self::PASSWORD, $email);
        $outcome = [
            'status' => $response->status(),
            'location' => $response->headers->get('Location'),
            'message' => $this->errorMessage(),
        ];
        $this->flushSession();

        return $outcome;
    }

    private function errorMessage(): string
    {
        return app('session.store')->get('errors')?->first('email') ?? '';
    }

    private function loginFrom(string $ip, string $password, ?string $email = null)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/'.admin_prefix().'/login', ['email' => $email ?? $this->admin->email, 'password' => $password]);
    }

    private function customerLoginFrom(string $ip, string $password)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $this->admin->email, 'password' => $password]);
    }
}
