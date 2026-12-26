<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The database ignores case, accents and invisible characters: every spelling that finds one account shares its count of failed sign-ins. */
class SignInAddressSpellingTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private const NEW_PASSWORD = 'Renewed-Passw0rd!42';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->customer = Customer::factory()->create(['email' => 'jane@example.com', 'password' => Hash::make(self::PASSWORD)]);
        Admin::factory()->create(['email' => 'jane@example.com', 'password' => Hash::make(self::PASSWORD)]);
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
    public function test_another_spelling_gives_no_new_budget(string $guard): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->signIn($guard, '192.0.2.'.$i, $this->spelling($i), 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->signIn($guard, '192.0.2.200', $this->spelling(13), self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest($guard);
        $this->signIn($guard, '192.0.2.201', 'jane@example.com', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest($guard);
    }

    #[DataProvider('guards')]
    public function test_the_limit_of_one_address_counts_the_spellings_together(string $guard): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->signIn($guard, '192.0.2.1', $this->spelling($i), 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->signIn($guard, '192.0.2.1', $this->spelling(7), self::PASSWORD);
        $this->assertGuest($guard);
    }

    public function test_the_client_api_counts_the_spellings_together(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->apiSignIn('192.0.2.'.$i, $this->spelling($i), 'Wrong-Passw0rd-'.$i);
        }

        $this->apiSignIn('192.0.2.200', $this->spelling(13), self::PASSWORD)->assertUnprocessable()->assertJsonMissingPath('token');
    }

    public function test_an_unknown_address_is_locked_like_a_known_one_whatever_its_spelling(): void
    {
        $this->freezeTime();
        $answers = [];
        foreach (['jane', 'nina'] as $name) {
            for ($i = 1; $i <= 10; $i++) {
                $this->apiSignIn('192.0.2.'.$i, str_replace('n', "n\u{034F}", $name).str_repeat("\u{FE0F}", $i).'@example.com', 'Wrong-Passw0rd');
            }
            $answers[] = $this->apiSignIn('192.0.2.200', $name.'@example.com', 'Wrong-Passw0rd')->json('errors.email.0');
        }

        $this->assertStringContainsString('600', $answers[0]);
        $this->assertSame($answers[0], $answers[1]);
    }

    public function test_a_password_reset_clears_the_budget_when_the_stored_address_holds_an_invisible_character(): void
    {
        Customer::whereKey($this->customer->id)->toBase()->update(['email' => "ja\u{034F}ne@example.com"]);
        for ($i = 1; $i <= 11; $i++) {
            $this->signIn('web', '192.0.2.'.$i, 'jane@example.com', 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();

        $this->post(route('password.store'), [
            'token' => Password::broker()->createToken($this->customer->fresh()), 'email' => 'jane@example.com',
            'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertRedirect(route('login'));

        $this->signIn('web', '192.0.2.200', 'jane@example.com', self::NEW_PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticated('web');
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

    private function apiSignIn(string $ip, string $email, string $password)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/client/auth/login', ['email' => $email, 'password' => $password]);
    }
}
