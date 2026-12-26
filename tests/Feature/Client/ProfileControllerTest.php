<?php

namespace Tests\Feature\Client;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\RefreshExtensionDatabase;

class ProfileControllerTest extends \Tests\TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = Customer::factory()->create([
            'password' => \Hash::make('password123'),
        ]);
        $this->actingAs($this->user, 'web');
    }

    public function test_profil_show()
    {
        $response = $this->get(route('front.profile.index'));
        $response->assertStatus(200);
        $response->assertViewIs('front.profile.edit');
    }

    public function test_update_profile()
    {
        $response = $this->post(route('front.profile.update'), [
            'firstname' => 'John',
            'lastname' => 'Doe',
            'country' => 'FR',
            'company_name' => 'Doe Industries',
            'billing_details' => 'Billing details here',
            'address' => 'test',
            'city' => 'roubaix',
            'region' => 'Test User',
            'country' => 'FR',
            'zipcode' => '59100',
        ]);

        $response->assertRedirect(route('front.profile.index'));
        $this->assertDatabaseHas('customers', [
            'id' => $this->user->id,
            'firstname' => 'John',
            'lastname' => 'Doe',
            'address' => $this->user->address,
            'city' => $this->user->city,
            'company_name' => $this->user->company_name,
            'billing_details' => $this->user->billing_details,
        ]);
    }

    private function disable2FA()
    {
        $this->user->twoFactorDisable();
    }

    public function test_update_password_without_confirmation()
    {
        $response = $this->post(route('front.profile.password'), [
            'password' => 'newpassword456',
            'currentpassword' => 'wrongconfirmation',
        ]);
        $response->assertSessionHasErrors(['currentpassword']);
        $this->assertFalse(\Hash::check('newpassword456', $this->user->fresh()->password));
    }

    public function test_update_password_with_invalid_two_factor_authentification()
    {
        $this->user->attachMetadata('2fa_verified', true);
        $this->user->attachMetadata('2fa_secret', 'SOMESECRET2FAKEY');
        // pour bypass le middleware
        \Session::put('2fa_verified_web', true);
        $response = $this->post(route('front.profile.password'), [
            'password' => 'newpassword456',
            'confirm_password' => 'newpassword456',
            'currentpassword' => 'password123',
            '2fa' => 'test',
        ]);
        $response->assertSessionHasErrors(['2fa']);
        $this->assertFalse(\Hash::check('newpassword456', $this->user->fresh()->password));
    }

    public function test_update_password_with_valid_two_factor_authentification()
    {
        $this->user->attachMetadata('2fa_verified', true);
        $this->user->attachMetadata('2fa_secret', 'SOMESECRET2FAKEY');
        // pour bypass le middleware
        \Session::put('2fa_verified_web', true);

        $response = $this->post(route('front.profile.password'), [
            'password' => 'newpassword456',
            'password_confirmation' => 'newpassword456',
            'currentpassword' => 'password123',
            '2fa' => app(\PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp('SOMESECRET2FAKEY'),
        ]);
        $response->assertRedirect(route('front.profile.index'));
        $this->assertTrue(\Hash::check('newpassword456', $this->user->fresh()->password));
    }

    public function test_profile_enables_two_factor_authentication()
    {
        \Session::put('2fa_secret', 'SOMESECRET2FAKEY');

        // pour bypass le middleware
        \Session::put('2fa_verified_web', true);
        $response = $this->post(route('front.profile.2fa'), [
            '2fa' => app(\PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp('SOMESECRET2FAKEY'),
        ]);

        $response->assertRedirect();
        $this->assertNotNull($this->user->getMetadata('2fa_secret'));
    }

    public function test_profile_disables_two_factor_authentication()
    {
        $this->user->attachMetadata('2fa_verified', true);
        $this->user->attachMetadata('2fa_secret', 'SOMESECRET2FAKEY');
        // pour bypass le middleware
        \Session::put('2fa_verified_web', true);
        $response = $this->post(route('front.profile.2fa'), [
            '2fa' => app(\PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp('SOMESECRET2FAKEY'),
        ]);

        $response->assertRedirect();
        $this->assertNull($this->user->getMetadata('2fa_secret'));
    }

    public function test_two_factor_options_require_a_recent_password_confirmation()
    {
        $this->user->setTwoFactorEmailOnNewIp(true);

        $this->withSession(['2fa_verified_web' => true])
            ->post(route('front.profile.2fa_options'))
            ->assertRedirect(route('password.confirm'));

        $this->assertTrue($this->user->fresh()->twoFactorEmailOnNewIpEnabled());
        $this->assertEmpty($this->user->fresh()->twoFactorTrustedIps());
    }

    public function test_two_factor_options_are_saved_after_a_password_confirmation()
    {
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('front.profile.2fa_options'), ['2fa_email_new_ip' => 'on'])
            ->assertRedirect(route('front.profile.index'));

        $this->assertEmpty($this->user->fresh()->twoFactorTrustedIps());
        $this->assertTrue($this->user->fresh()->twoFactorEmailOnNewIpEnabled());
    }

    public function test_recovery_codes_require_a_recent_password_confirmation()
    {
        $this->user->twoFactorEnable('SOMESECRET2FAKEY');

        $this->withSession(['2fa_verified_web' => true])
            ->get(route('front.profile.2fa_codes'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_downloads_recovery_codes()
    {
        $this->user->attachMetadata('2fa_verified', true);
        $codes = $this->user->twoFactorRecoveryCodes();

        $response = $this->withSession(['auth.password_confirmed_at' => time()])->get(route('front.profile.2fa_codes'));

        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename=2fa_recovery_codes_'.\Str::slug(config('app.name')).'.txt');
        $this->assertContains($codes[0], $this->user->twoFactorRecoveryCodes());
    }
}
