<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class KnownDeviceSignInBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-Passw0rd!';

    private const NEW_PASSWORD = 'Renewed-Passw0rd!42';

    private const CUSTOMER_COOKIE = 'login-account-device';

    private const STAFF_COOKIE = 'admin-login-account-device';

    private Customer $customer;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $this->customer = Customer::factory()->create(['email' => 'jane@example.com', 'password' => Hash::make(self::PASSWORD)]);
        $this->admin = Admin::factory()->create(['email' => 'jane@example.com', 'password' => Hash::make(self::PASSWORD)]);
    }

    public function test_a_known_device_still_signs_in_a_customer_whose_account_others_locked(): void
    {
        $device = $this->customerDevice();
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_known_device_still_signs_in_a_staff_member_whose_account_others_locked(): void
    {
        $device = $this->staffDevice();
        $this->failStaff(11);

        $this->staffLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->admin, 'admin');
    }

    public function test_an_unknown_device_stays_refused_while_the_account_is_locked(): void
    {
        $this->customerDevice();
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_the_device_of_another_customer_gives_no_budget(): void
    {
        $other = Customer::factory()->create(['email' => 'john@example.com', 'password' => Hash::make(self::PASSWORD)]);
        $device = $this->customerDevice($other->email);
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_a_customer_device_gives_no_budget_to_the_staff_account_of_the_same_address(): void
    {
        $device = $this->customerDevice();
        $this->failStaff(11);

        $this->staffLogin('192.0.2.200', self::PASSWORD, [self::STAFF_COOKIE => $device[self::CUSTOMER_COOKIE]])->assertSessionHasErrors('email');
        $this->assertGuest('admin');
    }

    public function test_a_made_up_device_gives_no_budget(): void
    {
        $this->failCustomer(11);
        $nonce = str_repeat('a', 40);
        $madeUp = $nonce.'|'.hash_hmac('sha256', 'login-account|jane@example.com|'.$nonce, 'not-the-application-key');

        $this->customerLogin('192.0.2.200', self::PASSWORD, [self::CUSTOMER_COOKIE => $madeUp])->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_failures_from_a_known_device_do_not_use_the_account_budget(): void
    {
        $device = $this->customerDevice();
        $this->failCustomer(10, $device);

        $this->customerLogin('192.0.2.200', self::PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_known_device_that_used_its_budget_falls_back_to_the_account_budget(): void
    {
        $device = $this->customerDevice();
        $this->failCustomer(10, $device);

        $this->customerLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_known_device_that_keeps_failing_is_refused(): void
    {
        $device = $this->customerDevice();
        $this->failCustomer(20, $device);

        $this->customerLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_two_devices_of_one_account_have_separate_budgets(): void
    {
        $first = $this->customerDevice();
        $second = $this->customerDevice();
        $this->failCustomer(10, $first);
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::PASSWORD, $second)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_malformed_device_cookie_is_a_plain_refusal_on_the_client_api(): void
    {
        foreach (['no-separator', 'a|b|c', '|', ['a' => 'b']] as $i => $value) {
            $this->unencryptedCookies = [self::CUSTOMER_COOKIE => $value];
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($i + 1)])->withCredentials()
                ->postJson('/api/client/auth/login', ['email' => $this->customer->email, 'password' => 'Wrong-Passw0rd-'.$i])
                ->assertUnprocessable()->assertJsonPath('errors.email.0', __('auth.failed'));
        }
    }

    public function test_the_client_api_issues_no_device_cookie_even_to_a_first_party_page(): void
    {
        $this->withHeaders(['Referer' => 'http://localhost/'])->withCredentials()
            ->postJson('/api/client/auth/login', ['email' => $this->customer->email, 'password' => self::PASSWORD])
            ->assertOk()->assertCookie('XSRF-TOKEN')->assertCookieMissing(self::CUSTOMER_COOKIE);
    }

    public function test_a_known_device_keeps_the_limit_of_its_address(): void
    {
        $this->freezeTime();
        $device = $this->customerDevice();
        for ($i = 1; $i <= 5; $i++) {
            $this->customerLogin('192.0.2.1', 'Wrong-Passw0rd-'.$i, $device);
        }
        $this->flushSession();

        $this->customerLogin('192.0.2.1', self::PASSWORD, $device);
        $this->assertGuest('web');
        $this->assertSame(trans('auth.throttle', ['seconds' => 60, 'minutes' => 1]), app('session.store')->get('errors')?->first('email'));
    }

    public function test_a_success_from_a_known_device_leaves_the_lock_of_unknown_devices(): void
    {
        $device = $this->customerDevice();
        $this->failCustomer(11);
        $this->customerLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasNoErrors();
        $this->signOut();

        $this->customerLogin('192.0.2.201', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_the_device_cookie_is_issued_only_on_success_and_changes_each_time(): void
    {
        $this->freezeTime();
        setting()->set('trust_device_days', 12);
        $this->customerLogin('192.0.2.1', 'Wrong-Passw0rd-1')->assertCookieMissing(self::CUSTOMER_COOKIE);
        $first = $this->customerLogin('192.0.2.2', self::PASSWORD)->getCookie(self::CUSTOMER_COOKIE);
        $this->signOut();
        $second = $this->customerLogin('192.0.2.3', self::PASSWORD)->getCookie(self::CUSTOMER_COOKIE);

        $this->assertNotNull($first);
        $this->assertNotSame($first->getValue(), $second?->getValue());
        $this->assertStringNotContainsString('jane', $first->getValue());
        $this->assertTrue($first->isHttpOnly());
        $this->assertSame((bool) config('session.secure'), $first->isSecure());
        $this->assertSame(now()->addDays(12)->getTimestamp(), $first->getExpiresTime());
    }

    public function test_a_device_stays_known_when_the_sign_in_renews_the_hash_of_the_password(): void
    {
        $oldHash = Hash::make(self::PASSWORD, ['rounds' => 5]);
        Customer::whereKey($this->customer->id)->toBase()->update(['password' => $oldHash]);
        Admin::whereKey($this->admin->id)->toBase()->update(['password' => $oldHash]);
        $customerDevice = $this->customerDevice();
        $staffDevice = $this->staffDevice();
        $this->assertNotSame($oldHash, $this->customer->fresh()->password);
        $this->assertNotSame($oldHash, $this->admin->fresh()->password);
        $this->failCustomer(11);
        $this->failStaff(11);

        $this->customerLogin('192.0.2.200', self::PASSWORD, $customerDevice)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
        $this->staffLogin('192.0.2.200', self::PASSWORD, $staffDevice)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->admin, 'admin');
    }

    public function test_a_banned_customer_gets_no_device_cookie(): void
    {
        $this->customer->attachMetadata('banned', 'true');

        $this->customerLogin('192.0.2.1', self::PASSWORD)->assertCookieMissing(self::CUSTOMER_COOKIE);
    }

    public function test_a_device_known_before_a_password_reset_is_forgotten(): void
    {
        $device = $this->customerDevice();
        $this->post(route('password.store'), $this->resetData(Password::broker()->createToken($this->customer)))->assertRedirect(route('login'));
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::NEW_PASSWORD, $device)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_a_device_known_before_a_customer_password_change_is_forgotten(): void
    {
        $device = $this->customerDevice();
        $this->customer->changePassword(self::NEW_PASSWORD);
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::NEW_PASSWORD, $device)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_a_device_known_before_a_staff_password_change_is_forgotten(): void
    {
        $device = $this->staffDevice();
        $this->admin->changePassword(self::NEW_PASSWORD);
        $this->failStaff(11);

        $this->staffLogin('192.0.2.200', self::NEW_PASSWORD, $device)->assertSessionHasErrors('email');
        $this->assertGuest('admin');
    }

    public function test_a_customer_password_reset_clears_the_account_budget(): void
    {
        $this->failCustomer(11);

        $this->post(route('password.store'), $this->resetData(Password::broker()->createToken($this->customer)))->assertRedirect(route('login'));

        $this->customerLogin('192.0.2.200', self::NEW_PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_customer_password_reset_through_the_api_clears_the_account_budget(): void
    {
        $this->failCustomer(11);

        $this->postJson(route('api.client.auth.reset-password'), $this->resetData(Password::broker()->createToken($this->customer)))->assertOk();

        $this->customerLogin('192.0.2.200', self::NEW_PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_staff_password_reset_clears_the_account_budget(): void
    {
        $this->failStaff(11);

        $this->post(route('admin.password.store'), $this->resetData(Password::broker('admins')->createToken($this->admin)))->assertRedirect(route('admin.login'));

        $this->staffLogin('192.0.2.200', self::NEW_PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->admin, 'admin');
    }

    public function test_a_refused_password_reset_keeps_the_account_budget(): void
    {
        $this->failCustomer(11);
        Password::broker()->createToken($this->customer);

        $this->post(route('password.store'), $this->resetData('not-the-token'))->assertSessionHasErrors('email');
        $this->flushSession();

        $this->customerLogin('192.0.2.200', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_a_customer_password_reset_keeps_the_staff_budget_of_the_same_address(): void
    {
        $this->failStaff(11);

        $this->post(route('password.store'), $this->resetData(Password::broker()->createToken($this->customer)))->assertRedirect(route('login'));

        $this->staffLogin('192.0.2.200', self::PASSWORD)->assertSessionHasErrors('email');
        $this->assertGuest('admin');
    }

    public function test_a_customer_device_already_signed_in_becomes_known(): void
    {
        $device = $this->openPage(self::CUSTOMER_COOKIE, $this->customer, 'web');
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_staff_device_already_signed_in_becomes_known(): void
    {
        $device = $this->openPage(self::STAFF_COOKIE, $this->admin, 'admin');
        $this->failStaff(11);

        $this->staffLogin('192.0.2.200', self::PASSWORD, $device)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->admin, 'admin');
    }

    public function test_a_known_device_gets_no_new_cookie_at_every_page(): void
    {
        $device = $this->openPage(self::CUSTOMER_COOKIE, $this->customer, 'web');
        $this->app['cookie']->flushQueuedCookies();
        $this->defaultCookies = $device;

        $this->actingAs($this->customer, 'web')->get(route('front.profile.index'))->assertOk()->assertCookieMissing(self::CUSTOMER_COOKIE);
    }

    public function test_a_guest_gets_no_device_cookie(): void
    {
        $this->get('/login')->assertOk()->assertCookieMissing(self::CUSTOMER_COOKIE)->assertCookieMissing(self::STAFF_COOKIE);
    }

    public function test_the_device_of_a_staff_member_signed_in_as_the_customer_does_not_become_known(): void
    {
        $this->actingAs($this->admin, 'admin')->actingAs($this->customer, 'web')->withSession(['autologin' => true, 'autologin_customer' => $this->customer->id])
            ->get(route('front.profile.index'))->assertCookieMissing(self::CUSTOMER_COOKIE)->assertCookie(self::STAFF_COOKIE);
    }

    public function test_a_customer_signs_in_after_a_password_reset_while_others_go_on_failing(): void
    {
        $this->failCustomer(11);
        $cookie = $this->post(route('password.store'), $this->resetData(Password::broker()->createToken($this->customer)))
            ->assertRedirect(route('login'))->getCookie(self::CUSTOMER_COOKIE);
        $this->failCustomer(11);

        $this->customerLogin('192.0.2.200', self::NEW_PASSWORD, [self::CUSTOMER_COOKIE => $cookie?->getValue()])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->customer, 'web');
    }

    public function test_a_staff_member_signs_in_after_a_password_reset_while_others_go_on_failing(): void
    {
        $this->failStaff(11);
        $cookie = $this->post(route('admin.password.store'), $this->resetData(Password::broker('admins')->createToken($this->admin)))
            ->assertRedirect(route('admin.login'))->getCookie(self::STAFF_COOKIE);
        $this->failStaff(11);

        $this->staffLogin('192.0.2.200', self::NEW_PASSWORD, [self::STAFF_COOKIE => $cookie?->getValue()])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->admin, 'admin');
    }

    // A session opened before the device cookie existed, or whose cookie has expired.
    private function openPage(string $cookieName, Customer|Admin $account, string $guard): array
    {
        $cookie = $this->actingAs($account, $guard)->get(route($guard === 'admin' ? 'admin.staffs.profile' : 'front.profile.index'))->assertOk()->getCookie($cookieName);
        $this->assertNotNull($cookie);
        $this->signOut();

        return [$cookieName => $cookie->getValue()];
    }

    private function resetData(string $token): array
    {
        return ['token' => $token, 'email' => 'jane@example.com', 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD];
    }

    private function customerDevice(?string $email = null): array
    {
        $cookie = $this->customerLogin('192.0.2.100', self::PASSWORD, [], $email)->getCookie(self::CUSTOMER_COOKIE);
        $this->assertNotNull($cookie);
        $this->signOut();

        return [self::CUSTOMER_COOKIE => $cookie->getValue()];
    }

    private function staffDevice(): array
    {
        $cookie = $this->staffLogin('192.0.2.100', self::PASSWORD)->getCookie(self::STAFF_COOKIE);
        $this->assertNotNull($cookie);
        $this->signOut();

        return [self::STAFF_COOKIE => $cookie->getValue()];
    }

    private function failCustomer(int $times, array $device = []): void
    {
        for ($i = 1; $i <= $times; $i++) {
            $this->customerLogin("192.0.2.$i", 'Wrong-Passw0rd-'.$i, $device);
        }
        $this->flushSession();
    }

    private function failStaff(int $times): void
    {
        for ($i = 1; $i <= $times; $i++) {
            $this->staffLogin("192.0.2.$i", 'Wrong-Passw0rd-'.$i);
        }
        $this->flushSession();
    }

    private function signOut(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function customerLogin(string $ip, string $password, array $device = [], ?string $email = null)
    {
        $this->defaultCookies = $device;

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $email ?? $this->customer->email, 'password' => $password]);
    }

    private function staffLogin(string $ip, string $password, array $device = [])
    {
        $this->defaultCookies = $device;

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/'.admin_prefix().'/login', ['email' => $this->admin->email, 'password' => $password]);
    }
}
