<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecondFactorAccountLockTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private const CAP = 5;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->secret = (new Google2FA)->generateSecretKey();
    }

    public function test_the_right_code_is_refused_like_a_wrong_one_once_the_cap_is_reached(): void
    {
        $customer = $this->customerWith2fa();
        $this->webMistakes($customer, self::CAP);
        $this->travel(2)->minutes();

        $wrong = $this->webVerify($customer, $this->wrongCode());
        $right = $this->webVerify($customer, $this->rightCode());

        $right->assertRedirect(route('auth.2fa'))->assertSessionHasErrors(['2fa' => __('validation.2fa_code')]);
        $this->assertSame($wrong->headers->get('Location'), $right->headers->get('Location'));
        $this->assertFalse(session()->get('2fa_verified_web', false));
    }

    public function test_one_mistake_less_than_the_cap_does_not_lock(): void
    {
        $customer = $this->customerWith2fa();
        $this->webMistakes($customer, self::CAP - 1);
        $this->travel(2)->minutes();

        $this->webVerify($customer, $this->rightCode())->assertRedirect('/client');
    }

    public function test_the_lock_ends_after_its_delay(): void
    {
        $customer = $this->customerWith2fa();
        $this->webMistakes($customer, self::CAP);

        $this->travel(4)->minutes();
        $this->webVerify($customer, $this->rightCode())->assertSessionHasErrors('2fa');

        $this->travel(61)->seconds();
        $this->webVerify($customer, $this->rightCode())->assertRedirect('/client');
    }

    public function test_mistakes_on_the_site_and_the_api_from_other_addresses_share_one_count(): void
    {
        $customer = $this->customerWith2fa();
        $pending = $this->apiPendingToken($customer);
        $this->webMistakes($customer, 3);
        for ($i = 0; $i < 2; $i++) {
            $this->apiVerify($pending, $this->wrongCode(), '198.51.100.'.($i + 1))->assertUnprocessable();
        }
        $this->travel(2)->minutes();

        $this->apiVerify($pending, $this->rightCode(), '203.0.113.9')
            ->assertUnprocessable()->assertJsonPath('errors.code.0', __('auth.2fa.invalid'))->assertJsonMissingPath('token');
    }

    public function test_a_valid_recovery_code_is_refused_and_kept_while_locked(): void
    {
        $customer = $this->customerWith2fa();
        $recovery = $customer->twoFactorRecoveryCodes()[0];
        $this->webMistakes($customer, self::CAP);
        $this->travel(2)->minutes();

        $this->webVerify($customer, $recovery)->assertSessionHasErrors('2fa');

        $this->assertContains($recovery, $customer->fresh()->twoFactorRecoveryCodes());
    }

    public function test_a_success_by_either_code_clears_earlier_mistakes(): void
    {
        $customer = $this->customerWith2fa();
        [$firstRecovery, $secondRecovery] = $customer->twoFactorRecoveryCodes();
        $this->webMistakes($customer, self::CAP - 1);
        $this->travel(70)->seconds();
        $this->webVerify($customer, $this->rightCode())->assertRedirect('/client');

        $this->travel(61)->seconds();
        $this->webMistakes($customer, self::CAP - 1);
        $this->travel(61)->seconds();
        $this->webVerify($customer, $firstRecovery)->assertRedirect('/client');

        $this->travel(61)->seconds();
        $this->webMistakes($customer, self::CAP - 1);
        $this->travel(61)->seconds();
        $this->webVerify($customer, $secondRecovery)->assertRedirect('/client');
    }

    public function test_the_cap_and_the_lock_length_follow_the_settings(): void
    {
        Setting::updateSettings(['mfa_device_max_attempts' => '2', 'mfa_device_lock_minutes' => '10']);
        $customer = $this->customerWith2fa();
        $this->webMistakes($customer, 2);
        $this->travel(6)->minutes();

        $this->webVerify($customer, $this->rightCode())->assertSessionHasErrors('2fa');
    }

    public function test_settings_below_one_keep_a_lock_that_lets_the_owner_in(): void
    {
        Setting::updateSettings(['mfa_device_max_attempts' => '0', 'mfa_device_lock_minutes' => '0']);
        $customer = $this->customerWith2fa();
        [$recovery] = $customer->twoFactorRecoveryCodes();
        $this->webVerify($customer, $recovery)->assertRedirect('/client');

        $this->webMistakes($customer, 1);

        $this->webVerify($customer, $this->rightCode())->assertSessionHasErrors('2fa');
    }

    public function test_a_locked_account_does_not_lock_another_one(): void
    {
        $customer = $this->customerWith2fa();
        $other = $this->customerWith2fa();
        $this->webMistakes($customer, self::CAP);

        $this->webVerify($other, $this->rightCode())->assertRedirect('/client');
    }

    public function test_staff_mistakes_from_any_address_lock_the_staff_account(): void
    {
        $admin = $this->adminWith2fa();
        for ($i = 0; $i < self::CAP; $i++) {
            $this->staffVerify($admin, $this->wrongCode(), '198.51.100.'.($i + 1))->assertSessionHasErrors('2fa');
        }
        $this->travel(2)->minutes();

        $this->staffVerify($admin, $this->rightCode(), '203.0.113.9')->assertSessionHasErrors(['2fa' => __('validation.2fa_code')]);
        $this->assertFalse(session()->get('2fa_verified_admin', false));
    }

    public function test_a_customer_and_a_staff_member_with_the_same_id_keep_their_own_count(): void
    {
        [$customer, $admin] = $this->createCustomerAndAdminWithTheSameId();
        $customer->forceFill(['password' => Hash::make(self::PASSWORD)])->save();
        $customer->twoFactorEnable($this->secret);
        $admin->twoFactorEnable($this->secret);
        $this->webMistakes($customer, self::CAP);

        $this->staffVerify($admin, $this->rightCode(), '203.0.113.9')->assertSessionHasNoErrors();
        $this->assertSame($admin->id, session()->get('2fa_verified_admin'));
    }

    public function test_the_staff_sign_in_check_is_throttled_per_staff_account_not_per_address(): void
    {
        $admin = $this->adminWith2fa();
        $this->post('/'.admin_prefix().'/login', ['email' => $admin->email, 'password' => self::PASSWORD]);
        for ($i = 0; $i < 6; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($i + 1)])
                ->post('/'.admin_prefix().'/2fa', ['2fa' => $this->wrongCode()])->assertStatus(302);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/'.admin_prefix().'/2fa', ['2fa' => $this->wrongCode()])->assertStatus(429);
    }

    private function customerWith2fa(): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->twoFactorEnable($this->secret);

        return $customer;
    }

    private function adminWith2fa(): Admin
    {
        $admin = Admin::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $admin->twoFactorEnable($this->secret);

        return $admin;
    }

    private function webMistakes(Customer $customer, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->webVerify($customer, $this->wrongCode(), '198.51.100.'.($i + 1))->assertSessionHasErrors('2fa');
        }
    }

    private function webVerify(Customer $customer, string $code, string $ip = '192.0.2.1')
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($customer, 'web')->withServerVariables(['REMOTE_ADDR' => $ip])->post('/2fa', ['2fa' => $code]);
    }

    private function staffVerify(Admin $admin, string $code, string $ip)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($admin, 'admin')->withServerVariables(['REMOTE_ADDR' => $ip])->post('/'.admin_prefix().'/2fa', ['2fa' => $code]);
    }

    private function apiPendingToken(Customer $customer): string
    {
        return $this->postJson('/api/client/auth/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertOk()->assertJson(['requires_2fa' => true])->json('token');
    }

    private function apiVerify(string $token, string $code, string $ip)
    {
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/client/auth/2fa/verify', ['code' => $code]);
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
