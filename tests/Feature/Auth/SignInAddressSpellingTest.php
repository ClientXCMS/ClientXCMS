<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every spelling of an address that finds one account shares its count of failed sign-ins. */
class SignInAddressSpellingTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $customer = Customer::factory()->create(['email' => 'jane@example.com', 'password' => Hash::make(self::PASSWORD)]);
        Admin::factory()->create(['id' => $customer->id, 'email' => 'jane@example.com', 'password' => Hash::make(self::PASSWORD)]);
    }

    public static function guards(): array
    {
        return ['customer' => ['web'], 'staff' => ['admin']];
    }

    #[DataProvider('guards')]
    public function test_another_spelling_finds_the_account(string $guard): void
    {
        $this->signIn($guard, '192.0.2.1', $this->spelling(1), self::PASSWORD)->assertSessionHasNoErrors();

        $this->assertAuthenticated($guard);
    }

    #[DataProvider('guards')]
    public function test_the_limit_counts_the_spellings_together(string $guard): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->signIn($guard, '192.0.2.1', $this->spelling($i), 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->signIn($guard, '192.0.2.1', $this->spelling(6), self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest($guard);
        $this->signIn($guard, '192.0.2.1', 'jane@example.com', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest($guard);

        $this->signIn($guard, '192.0.2.2', 'jane@example.com', self::PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticated($guard);
    }

    public function test_each_account_has_its_own_count(): void
    {
        foreach (['lukasz@example.com', 'łukasz@example.com'] as $email) {
            Customer::factory()->create(['email' => $email, 'password' => Hash::make(self::PASSWORD)]);
        }
        for ($i = 1; $i <= 5; $i++) {
            $this->signIn('web', '192.0.2.1', 'lukasz@example.com', 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->signIn('web', '192.0.2.1', 'łukasz@example.com', self::PASSWORD)->assertSessionHasNoErrors();
        $this->assertSame('łukasz@example.com', auth('web')->user()->email);
    }

    public function test_customers_and_staff_keep_separate_counts(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->signIn('web', '192.0.2.1', 'jane@example.com', 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->signIn('admin', '192.0.2.1', 'jane@example.com', self::PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticated('admin');
    }

    #[DataProvider('guards')]
    public function test_a_successful_sign_in_clears_the_count(string $guard): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->signIn($guard, '192.0.2.1', $this->spelling($i), 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();
        $this->signIn($guard, '192.0.2.1', 'jane@example.com', self::PASSWORD)->assertSessionHasNoErrors();
        auth($guard)->logout();
        $this->flushSession();

        $this->signIn($guard, '192.0.2.1', $this->spelling(5), 'Wrong-Passw0rd');
        $this->signIn($guard, '192.0.2.1', 'jane@example.com', self::PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticated($guard);
    }

    #[DataProvider('guards')]
    public function test_a_known_and_an_unknown_address_get_the_same_answer(string $guard): void
    {
        $this->freezeTime();
        $answers = [];
        foreach (['jane', 'nina'] as $name) {
            for ($i = 1; $i <= 5; $i++) {
                $this->signIn($guard, '192.0.2.1', str_replace('n', "n\u{034F}", $name).str_repeat("\u{FE0F}", $i).'@example.com', 'Wrong-Passw0rd');
            }
            $this->signIn($guard, '192.0.2.1', $name.'@example.com', 'Wrong-Passw0rd');
            $answers[] = session('errors')->first('email');
            $this->flushSession();
        }

        $this->assertSame(trans('auth.throttle', ['seconds' => 60, 'minutes' => 1]), $answers[0]);
        $this->assertSame($answers[0], $answers[1]);
    }

    private function spelling(int $n): string
    {
        $invisible = str_repeat("\u{034F}", $n);

        return ['ja'.$invisible.'ne', "jan\u{00E9}".$invisible, 'J'.$invisible.'ANE'][$n % 3].'@example.com';
    }

    private function signIn(string $guard, string $ip, string $email, string $password)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post($guard === 'admin' ? '/'.admin_prefix().'/login' : '/login', ['email' => $email, 'password' => $password]);
    }
}
