<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SignInFailureLogTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Notification::fake();
        $this->secret = (new Google2FA)->generateSecretKey();
    }

    public function test_a_wrong_web_password_writes_one_line(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        $this->post('/login', ['email' => $customer->email, 'password' => 'Wrong-Passw0rd!'])->assertSessionHasErrors('email');

        $this->assertSame(1, $this->failures($customer));
    }

    public function test_a_wrong_code_at_the_site_second_factor_is_logged(): void
    {
        $customer = $this->customerWith2fa();

        $this->actingAs($customer, 'web')->post(route('auth.2fa'), ['2fa' => $this->wrongCode()])->assertSessionHasErrors('2fa');

        $this->assertSame(1, $this->failures($customer));
    }

    public function test_a_wrong_email_code_at_the_site_second_factor_is_logged(): void
    {
        Setting::updateSettings(['force_2fa_client' => 'true']);
        $customer = $this->customerWith2fa();
        $customer->setTwoFactorEmailOnNewIp(true);
        $customer->attachMetadata('2fa_email_code', Hash::make('123456'));
        $customer->attachMetadata('2fa_email_code_expires_at', now()->addMinutes(5)->toDateTimeString());

        $this->actingAs($customer->fresh(), 'web')->withSession(['2fa_totp_verified_web' => true])
            ->post(route('auth.2fa'), ['2fa' => '654321'])->assertSessionHasErrors('2fa');

        $this->assertSame(1, $this->failures($customer));
    }

    public function test_a_right_code_at_the_site_second_factor_logs_no_failure(): void
    {
        $customer = $this->customerWith2fa();

        $this->actingAs($customer, 'web')->post(route('auth.2fa'), ['2fa' => (new Google2FA)->getCurrentOtp($this->secret)])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->failures($customer));
    }

    public function test_a_wrong_code_at_the_staff_second_factor_is_logged(): void
    {
        $admin = Admin::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $admin->twoFactorEnable($this->secret);
        session()->forget('2fa_verified_admin');

        $this->actingAs($admin, 'admin')->post('/'.admin_prefix().'/2fa', ['2fa' => $this->wrongCode()])->assertSessionHasErrors('2fa');

        $this->assertSame(1, ActionLog::where('action', ActionLog::FAILED_LOGIN)->where('model', Admin::class)->where('model_id', $admin->id)->where('staff_id', $admin->id)->count());
    }

    public function test_a_wrong_email_code_at_the_staff_second_factor_is_logged(): void
    {
        Setting::updateSettings(['force_2fa_admin' => 'true']);
        $admin = Admin::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $admin->twoFactorEnable($this->secret);
        $admin->setTwoFactorEmailOnNewIp(true);
        $admin->attachMetadata('2fa_email_code', Hash::make('123456'));
        $admin->attachMetadata('2fa_email_code_expires_at', now()->addMinutes(5)->toDateTimeString());
        session()->forget('2fa_verified_admin');

        $this->actingAs($admin->fresh(), 'admin')->withSession(['2fa_totp_verified_admin' => true])
            ->post('/'.admin_prefix().'/2fa', ['2fa' => '654321'])->assertSessionHasErrors('2fa');

        $this->assertSame(1, ActionLog::where('action', ActionLog::FAILED_LOGIN)->where('model', Admin::class)->where('model_id', $admin->id)->count());
    }

    public function test_an_api_sign_in_on_a_banned_account_is_logged(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->attachMetadata('banned', 'true');

        $this->postJson('/api/client/auth/login', ['email' => $customer->email, 'password' => self::PASSWORD])->assertUnprocessable();

        $this->assertSame(1, $this->failures($customer));
        $this->assertSame(0, ActionLog::where('action', ActionLog::NEW_LOGIN)->count());
    }

    public function test_a_site_sign_in_on_a_banned_account_is_logged_as_a_failure(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->attachMetadata('banned', 'true');
        $logins = 0;
        Event::listen(Login::class, function () use (&$logins) {
            $logins++;
        });

        $this->post('/login', ['email' => $customer->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');

        $this->assertSame(1, $this->failures($customer));
        $this->assertSame(0, ActionLog::where('action', ActionLog::NEW_LOGIN)->count());
        $this->assertSame(0, $logins);
        $this->assertGuest('web');
    }

    public function test_a_wrong_password_on_a_banned_account_gets_the_usual_answer(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->attachMetadata('banned', 'true');
        $customer->attachMetadata('banned_reason', 'Unpaid invoices');

        $this->post('/login', ['email' => $customer->email, 'password' => 'Wrong-Passw0rd!'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertSame(1, $this->failures($customer));
    }

    public function test_a_site_sign_in_on_an_account_in_good_standing_is_logged_as_a_success(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        $this->post('/login', ['email' => $customer->email, 'password' => self::PASSWORD])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->failures($customer));
        $this->assertSame(1, ActionLog::where('action', ActionLog::NEW_LOGIN)->where('model', Customer::class)->where('model_id', $customer->id)->count());
        $this->assertAuthenticatedAs($customer, 'web');
    }

    public function test_a_site_sign_in_with_remember_me_keeps_the_customer_signed_in(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        $this->post('/login', ['email' => $customer->email, 'password' => self::PASSWORD, 'remember' => 'on'])
            ->assertSessionHasNoErrors()
            ->assertCookie(Auth::guard('web')->getRecallerName());
    }

    public function test_a_site_sign_in_without_remember_me_sets_no_remember_cookie(): void
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);

        $this->post('/login', ['email' => $customer->email, 'password' => self::PASSWORD])
            ->assertSessionHasNoErrors()
            ->assertCookieMissing(Auth::guard('web')->getRecallerName());
    }

    private function failures(Customer $customer): int
    {
        return ActionLog::where('action', ActionLog::FAILED_LOGIN)->where('model', Customer::class)->where('model_id', $customer->id)->count();
    }

    private function customerWith2fa(): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $customer->twoFactorEnable($this->secret);
        session()->forget('2fa_verified_web');

        return $customer->fresh();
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
