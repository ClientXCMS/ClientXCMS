<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class ProfileSecondFactorCheckTest extends TestCase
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

    public function test_the_site_profile_refuses_a_code_already_used(): void
    {
        $customer = $this->customerWith2fa();
        $this->assertTrue($customer->verifyDeviceFactor($this->rightCode()));

        $this->actingAs($customer, 'web')->post(route('front.profile.2fa'), ['2fa' => $this->rightCode()])
            ->assertSessionHasErrors(['2fa' => __('validation.2fa_code')]);

        $this->assertTrue($customer->fresh()->twoFactorEnabled());
    }

    public function test_the_site_profile_refuses_the_right_code_while_the_second_factor_is_locked(): void
    {
        $customer = $this->customerWith2fa();
        $this->lock($customer);

        $this->actingAs($customer, 'web')->post(route('front.profile.2fa'), ['2fa' => $this->rightCode()])
            ->assertSessionHasErrors(['2fa' => __('validation.2fa_code')]);

        $this->assertTrue($customer->fresh()->twoFactorEnabled());
    }

    public function test_the_site_profile_still_accepts_a_fresh_code(): void
    {
        $customer = $this->customerWith2fa();

        $this->actingAs($customer, 'web')->post(route('front.profile.2fa'), ['2fa' => $this->rightCode()])
            ->assertSessionHasNoErrors();

        $this->assertFalse($customer->fresh()->twoFactorEnabled());
    }

    public function test_the_site_profile_refuses_a_recovery_code_and_keeps_it(): void
    {
        $customer = $this->customerWith2fa();
        $recovery = $customer->twoFactorRecoveryCodes()[0];

        $this->actingAs($customer, 'web')->post(route('front.profile.2fa'), ['2fa' => $recovery])
            ->assertSessionHasErrors('2fa');

        $this->assertTrue($customer->fresh()->twoFactorEnabled());
        $this->assertContains($recovery, $customer->fresh()->twoFactorRecoveryCodes());
    }

    public function test_mistakes_on_the_profile_count_towards_the_lock_of_the_sign_in(): void
    {
        $customer = $this->customerWith2fa();
        for ($i = 0; $i < self::CAP; $i++) {
            $this->actingAs($customer, 'web')->post(route('front.profile.2fa'), ['2fa' => $this->wrongCode()])->assertSessionHasErrors('2fa');
        }

        $this->assertFalse($customer->fresh()->verifyDeviceFactor($this->rightCode()));
    }

    public function test_a_password_change_refuses_the_right_code_while_the_second_factor_is_locked(): void
    {
        $customer = $this->customerWith2fa();
        $this->lock($customer);

        $this->actingAs($customer, 'web')->post(route('front.profile.password'), [
            'currentpassword' => self::PASSWORD,
            'password' => 'New-Passw0rd-2026!',
            'password_confirmation' => 'New-Passw0rd-2026!',
            '2fa' => $this->rightCode(),
        ])->assertSessionHasErrors('2fa');

        $this->assertTrue(Hash::check(self::PASSWORD, $customer->fresh()->password));
    }

    public function test_the_staff_profile_refuses_the_right_code_while_the_second_factor_is_locked(): void
    {
        $admin = Admin::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $admin->twoFactorEnable($this->secret);
        $admin->markTwoFactorStep();
        $this->lock($admin);

        $this->actingAs($admin, 'admin')->post('/'.admin_prefix().'/profile/2fa', ['2fa' => $this->rightCode()])
            ->assertSessionHasErrors(['2fa' => __('validation.2fa_code')]);

        $this->assertTrue($admin->fresh()->twoFactorEnabled());
    }

    public function test_the_api_refuses_to_disable_the_second_factor_with_a_code_already_used(): void
    {
        $customer = $this->customerWith2fa();
        $this->assertTrue($customer->verifyDeviceFactor($this->rightCode()));

        $this->apiAs($customer)->postJson('/api/client/profile/2fa', ['code' => $this->rightCode()])
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->assertTrue($customer->fresh()->twoFactorEnabled());
    }

    public function test_the_api_accepts_a_fresh_code_for_the_recovery_codes_and_to_disable(): void
    {
        $customer = $this->customerWith2fa();
        $recovery = $customer->twoFactorRecoveryCodes()[0];

        $this->apiAs($customer)->postJson('/api/client/profile/2fa/recovery-codes', ['code' => $this->rightCode()])
            ->assertOk()->assertJsonPath('recovery_codes.0', $recovery);
        $customer->detachMetadata('2fa_totp_last_step');

        $this->apiAs($customer->fresh())->postJson('/api/client/profile/2fa', ['code' => $this->rightCode()])
            ->assertOk()->assertJsonPath('enabled', false);
        $this->assertFalse($customer->fresh()->twoFactorEnabled());
    }

    public function test_the_api_refuses_the_recovery_codes_while_the_second_factor_is_locked(): void
    {
        $customer = $this->customerWith2fa();
        $this->lock($customer);

        $this->apiAs($customer)->postJson('/api/client/profile/2fa/recovery-codes', ['code' => $this->rightCode()])
            ->assertUnprocessable()->assertJsonMissingPath('recovery_codes');
    }

    public function test_enabling_checks_the_code_of_the_new_secret(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        $this->actingAs($customer, 'web')->withSession(['2fa_secret' => $this->secret])
            ->post(route('front.profile.2fa'), ['2fa' => $this->rightCode()])
            ->assertSessionHasNoErrors();

        $this->assertTrue($customer->fresh()->twoFactorEnabled());
    }

    public function test_the_legacy_check_refuses_a_code_already_used_and_a_locked_account(): void
    {
        $customer = $this->customerWith2fa();
        $this->assertTrue($customer->verifyDeviceFactor($this->rightCode()));
        $this->assertFalse($customer->fresh()->isValidate2FA($this->rightCode()));

        $other = $this->customerWith2fa();
        $this->lock($other);
        $this->assertFalse($other->fresh()->isValidate2FA($this->rightCode()));
    }

    public function test_the_legacy_check_still_accepts_a_fresh_code_and_a_recovery_code(): void
    {
        $customer = $this->customerWith2fa();
        $recovery = $customer->twoFactorRecoveryCodes()[0];

        $this->assertTrue($customer->isValidate2FA($this->rightCode()));
        $this->assertTrue($customer->fresh()->isValidate2FA($recovery));
        $this->assertNotContains($recovery, $customer->fresh()->twoFactorRecoveryCodes());
    }

    public function test_the_legacy_check_leaves_an_account_without_second_factor_untouched(): void
    {
        $customer = Customer::factory()->create();

        $this->assertFalse($customer->isValidate2FA('123456'));
        $this->assertFalse($customer->fresh()->hasMetadata('2fa_recovery_codes'));
    }

    public function test_a_code_sent_as_a_list_is_refused_without_error(): void
    {
        $customer = $this->customerWith2fa();

        $this->actingAs($customer, 'web')->post(route('front.profile.2fa'), ['2fa' => [$this->rightCode()]])
            ->assertRedirect()->assertSessionHasErrors('2fa');

        $this->assertTrue($customer->fresh()->twoFactorEnabled());
    }

    private function customerWith2fa(): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->twoFactorEnable($this->secret);
        $customer->markTwoFactorStep();

        return $customer;
    }

    private function lock(Customer|Admin $account): void
    {
        for ($i = 0; $i < self::CAP; $i++) {
            $this->assertFalse($account->verifyDeviceFactor($this->wrongCode()));
        }
    }

    private function apiAs(Customer $customer)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$customer->createToken('client-api', ['client-api'])->plainTextToken]);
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
