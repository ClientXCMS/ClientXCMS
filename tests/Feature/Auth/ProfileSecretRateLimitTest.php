<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ProfileSecretRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'SOMESECRET2FAKEY';

    private const BUDGET = 6;

    private function wrongCode(): string
    {
        $google = app(Google2FA::class);
        foreach (['000000', '000001', '000002', '000003'] as $code) {
            if (! $google->verifyKey(self::SECRET, $code)) {
                return $code;
            }
        }
        $this->fail('no wrong code found');
    }

    private function customerWith2fa(): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make('password123')]);
        $customer->twoFactorEnable(self::SECRET);

        return $customer;
    }

    private function customerSession(Customer $customer): static
    {
        return $this->actingAs($customer, 'web')->withSession(['2fa_verified_web' => $customer->id]);
    }

    private function changeCustomerPassword(Customer $customer, string $current, string $code)
    {
        return $this->customerSession($customer)->post(route('front.profile.password'), [
            'currentpassword' => $current,
            '2fa' => $code,
            'password' => 'Changed-Passw0rd-2026!',
            'password_confirmation' => 'Changed-Passw0rd-2026!',
        ]);
    }

    public function test_customer_can_change_password_after_a_few_mistakes(): void
    {
        $customer = $this->customerWith2fa();

        $this->changeCustomerPassword($customer, 'not-the-password', $this->wrongCode())->assertSessionHasErrors('currentpassword');
        $this->changeCustomerPassword($customer, 'password123', app(Google2FA::class)->getCurrentOtp(self::SECRET))->assertRedirect(route('front.profile.index'));

        $this->assertTrue(Hash::check('Changed-Passw0rd-2026!', $customer->fresh()->password));
    }

    public function test_customer_budget_does_not_block_another_account(): void
    {
        $customer = $this->customerWith2fa();
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->changeCustomerPassword($customer, 'not-the-password', $this->wrongCode());
        }

        $other = $this->customerWith2fa();
        $this->changeCustomerPassword($other, 'password123', app(Google2FA::class)->getCurrentOtp(self::SECRET))->assertRedirect(route('front.profile.index'));
    }

    public static function customerSecretRoutes(): iterable
    {
        yield 'web password' => ['post', 'front.profile.password'];
        yield 'web 2fa' => ['post', 'front.profile.2fa'];
        yield 'web account deletion' => ['delete', 'front.profile.delete.confirm'];
        yield 'web security question' => ['post', 'front.profile.security_question'];
        yield 'web password confirmation' => ['post', 'password.confirm.store'];
        yield 'api password' => ['put', '/api/client/profile/password'];
        yield 'api 2fa' => ['post', '/api/client/profile/2fa'];
        yield 'api recovery codes' => ['post', '/api/client/profile/2fa/recovery-codes'];
        yield 'api security question' => ['post', '/api/client/profile/security-question'];
        yield 'api account deletion' => ['delete', '/api/client/profile'];
    }

    #[DataProvider('customerSecretRoutes')]
    public function test_every_customer_secret_check_draws_on_the_shared_budget(string $method, string $target): void
    {
        $customer = $this->customerWith2fa();
        $token = $customer->createToken('client-api', ['*'])->plainTextToken;
        $send = function () use ($customer, $method, $target, $token) {
            if (! str_starts_with($target, '/api/')) {
                return $this->customerSession($customer)->{$method}(route($target));
            }
            $this->app['auth']->forgetGuards();

            return $this->json($method, $target, [], ['Authorization' => 'Bearer '.$token]);
        };

        $this->assertNotSame(429, $send()->status());
        for ($i = 1; $i < self::BUDGET; $i++) {
            $this->changeCustomerPassword($customer, 'not-the-password', $this->wrongCode())->assertSessionHasErrors('currentpassword');
        }

        $send()->assertStatus(429);
        $this->assertNotNull($customer->fresh());
        $this->assertTrue(Hash::check('password123', $customer->fresh()->password));
    }

    public static function staffSecretRoutes(): iterable
    {
        yield 'staff 2fa' => ['post', 'admin.profile.2fa'];
        yield 'staff password' => ['put', 'admin.profile.password'];
        yield 'staff security question' => ['post', 'admin.profile.security_question'];
        yield 'staff password confirmation' => ['post', 'admin.password.confirm'];
    }

    #[DataProvider('staffSecretRoutes')]
    public function test_every_staff_secret_check_draws_on_the_shared_budget(string $method, string $name): void
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::first();
        $admin->forceFill(['password' => Hash::make('password')])->save();
        $admin->twoFactorEnable(self::SECRET);
        $staff = fn () => $this->actingAs($admin, 'admin')->withSession(['2fa_verified_admin' => $admin->id]);

        $this->assertNotSame(429, $staff()->{$method}(route($name))->status());
        for ($i = 1; $i < self::BUDGET; $i++) {
            $staff()->post(route('admin.password.confirm'), ['password' => 'not-the-password'])->assertSessionHasErrors('password');
        }

        $staff()->{$method}(route($name))->assertStatus(429);
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }
}
