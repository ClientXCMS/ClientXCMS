<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * "Second factor passed" and "opened by a staff member" belong to one account: a session that changes user
 * must not carry them over.
 */
class SecondFactorAccountBindingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    private const OTHER_IP = '203.0.113.50';

    /** Session cookie of the simulated browser: nothing else survives between two requests. */
    private ?string $cookie = null;

    private function browse(string $method, string $url, array $data = [], ?string $ip = null, array $server = []): TestResponse
    {
        app('auth')->forgetGuards();
        app('session')->driver()->flush();
        $this->withoutVite();
        $this->unencryptedCookies = [];
        $name = config('session.cookie');
        if ($this->cookie !== null) {
            $this->withUnencryptedCookie($name, $this->cookie);
        }
        if ($ip !== null) {
            $server['REMOTE_ADDR'] = $ip;
        }
        $response = $this->call($method, $url, $data, $this->prepareCookiesForRequest(), [], $server);
        // A bearer call keeps the cookie the browser already has.
        foreach (isset($server['HTTP_AUTHORIZATION']) ? [] : $response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                $this->cookie = $cookie->getValue();
            }
        }

        return $response;
    }

    private function customer(string $password, bool $twoFactor = false): Customer
    {
        $customer = Customer::factory()->create(['password' => Hash::make($password)]);
        if ($twoFactor) {
            $customer->attachMetadata('2fa_secret', Crypt::encryptString(self::SECRET));
        }

        return $customer;
    }

    private function superAdmin(): Admin
    {
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);
        $super = Admin::first();
        $super->role->update(['is_admin' => true, 'level' => 100]);
        $super->forceFill(['password' => Hash::driver('bcrypt')->make('super-password')])->save();
        $super->attachMetadata('2fa_secret', Crypt::encryptString(self::SECRET));

        return $super;
    }

    private function staff(array $permissions = []): Admin
    {
        $role = Role::create(['name' => 'Support', 'level' => 1, 'is_admin' => false]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

        return Admin::factory()->create(['role_id' => $role->id, 'password' => Hash::driver('bcrypt')->make('staff-password')]);
    }

    private function code(string $secret = self::SECRET): string
    {
        return (new Google2FA)->getCurrentOtp($secret);
    }

    public function test_customer_flag_does_not_follow_to_another_account(): void
    {
        $first = $this->customer('first-password');
        $second = $this->customer('second-password', true);

        $this->browse('POST', '/login', ['email' => $first->email, 'password' => 'first-password'])->assertRedirect();
        $this->browse('GET', '/client/profile')->assertOk();
        $secret = app('session')->driver()->get('2fa_secret');
        $this->browse('POST', '/client/profile/2fa', ['2fa' => $this->code($secret)])->assertRedirect()->assertSessionHasNoErrors();
        // The account that enabled 2FA stays signed in.
        $this->browse('GET', '/client/profile')->assertOk();
        $this->assertTrue($first->fresh()->twoFactorEnabled());

        // The account goes away, its browser keeps the session.
        $first->fresh()->forceDelete();
        $this->browse('POST', '/login', ['email' => $second->email, 'password' => 'second-password'], self::OTHER_IP)->assertRedirect();

        $this->browse('GET', '/client/profile', [], self::OTHER_IP)->assertRedirect(route('auth.2fa'));
        $this->browse('POST', '/2fa', ['2fa' => $this->code()], self::OTHER_IP)->assertRedirect()->assertSessionHasNoErrors();
        $this->browse('GET', '/client/profile', [], self::OTHER_IP)->assertOk();
    }

    public function test_client_api_call_does_not_mark_the_browser_session(): void
    {
        $caller = $this->customer('caller-password');
        $other = $this->customer('other-password', true);
        $token = $caller->createToken('client-api', ['client-api'])->plainTextToken;

        $this->browse('GET', '/login')->assertOk();
        $secret = (new Google2FA)->generateSecretKey();
        $this->browse('POST', '/api/client/profile/2fa', ['secret' => $secret, 'code' => $this->code($secret)], null, [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json',
        ])->assertOk()->assertJsonPath('enabled', true);

        $this->browse('POST', '/login', ['email' => $other->email, 'password' => 'other-password'])->assertRedirect();
        $this->assertFalse(app('session')->driver()->has('2fa_verified_web'));
        $this->browse('GET', '/client/profile')->assertRedirect(route('auth.2fa'));
    }

    public function test_first_step_and_flags_of_older_sessions_do_not_count(): void
    {
        $customer = $this->customer('password', true);
        $other = $this->customer('password', true);

        $customer->markTwoFactorStep('totp_verified');
        $this->assertTrue($customer->passedTwoFactorStep('totp_verified'));
        $this->assertFalse($customer->twoFactorVerified());
        $this->assertFalse($other->passedTwoFactorStep('totp_verified'));

        // Written before the flag named an account; "1" must not match the account with ID 1 either.
        Session::put('2fa_verified_web', true);
        $this->assertFalse((new Customer)->forceFill(['id' => 1])->twoFactorVerified());
        $this->assertFalse($customer->twoFactorVerified());
    }

    public function test_disabling_the_2fa_of_a_customer_leaves_the_staff_session_alone(): void
    {
        $this->superAdmin();
        $customer = $this->customer('password', true);
        $staff = $this->staff([Permission::MANAGE_CUSTOMERS]);

        $this->actingAs($staff, 'admin')
            ->post(route('admin.customers.action', ['customer' => $customer, 'action' => 'disable2FA']))
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('2fa_verified_web');
        $this->assertFalse($customer->fresh()->twoFactorEnabled());
    }

    public function test_staff_flag_does_not_follow_to_another_staff_account(): void
    {
        $super = $this->superAdmin();
        $staff = $this->staff();

        $this->browse('POST', route('admin.login'), ['email' => $staff->email, 'password' => 'staff-password'])->assertRedirect();
        $this->browse('GET', route('admin.staffs.profile'))->assertOk();
        $secret = app('session')->driver()->get('2fa_secret_admin');
        $this->browse('POST', route('admin.profile.2fa'), ['2fa' => $this->code($secret)])->assertRedirect()->assertSessionHasNoErrors();
        $this->browse('GET', route('admin.staffs.profile'))->assertOk();

        $this->browse('POST', route('admin.login'), ['email' => $super->email, 'password' => 'super-password'], self::OTHER_IP)->assertRedirect();
        $this->browse('GET', route('admin.dashboard'), [], self::OTHER_IP)->assertRedirect(route('admin.auth.2fa'));

        $this->browse('POST', route('admin.auth.2fa'), ['2fa' => $this->code()], self::OTHER_IP)->assertRedirect()->assertSessionHasNoErrors();
        $this->browse('GET', route('admin.dashboard'), [], self::OTHER_IP)->assertOk();
        $this->assertSame($super->id, auth('admin')->id());
    }

    public function test_log_in_as_customer_does_not_waive_the_staff_second_factor(): void
    {
        $super = $this->superAdmin();
        $staff = $this->staff([Permission::AUTOLOGIN_CUSTOMER, 'admin.show_customers']);
        $customer = $this->customer('password', true);

        $this->browse('POST', route('admin.login'), ['email' => $staff->email, 'password' => 'staff-password'])->assertRedirect();
        $this->browse('POST', route('admin.customers.autologin', $customer))->assertRedirect();
        // Staff opens the customer area without the code of the customer.
        $this->browse('GET', '/client/profile')->assertOk();
        $this->assertSame($customer->id, auth('web')->id());

        $this->browse('POST', route('admin.login'), ['email' => $super->email, 'password' => 'super-password'], self::OTHER_IP)->assertRedirect();
        $this->browse('GET', route('admin.dashboard'), [], self::OTHER_IP)->assertRedirect(route('admin.auth.2fa'));

        // The customer session of the previous staff member is closed, and the sign-in is logged.
        $this->assertNull(auth('web')->id());
        $this->assertTrue(ActionLog::where('action', ActionLog::NEW_LOGIN)->where('staff_id', $super->id)->exists());
    }

    public function test_signing_in_again_keeps_the_page_that_was_asked_for(): void
    {
        $super = $this->superAdmin();
        $super->detachMetadata('2fa_secret');

        $this->actingAs($super, 'admin')->withSession(['url.intended' => route('admin.staffs.profile'), 'left_over' => 1])
            ->post(route('admin.login'), ['email' => $super->email, 'password' => 'super-password'])
            ->assertRedirect(route('admin.staffs.profile'))
            ->assertSessionMissing('left_over');
    }

    public function test_console_sign_in_link_waives_the_code_for_its_own_account_only(): void
    {
        $super = $this->superAdmin();
        $super->attachMetadata('autologin_key', hash('sha256', 'link-token'));
        $super->attachMetadata('autologin_expires_at', now()->addMinutes(5));
        $link = URL::signedRoute('admin.autologin', ['id' => $super->id, 'token' => 'link-token']);

        $this->browse('GET', $link)->assertRedirect(route('admin.dashboard'));
        $this->browse('GET', route('admin.dashboard'))->assertOk();

        // The password alone, in the same browser, is a normal sign-in again.
        $this->browse('POST', route('admin.login'), ['email' => $super->email, 'password' => 'super-password'])->assertRedirect();
        $this->browse('GET', route('admin.dashboard'))->assertRedirect(route('admin.auth.2fa'));
    }

    private function openCustomerAsStaff(): array
    {
        $this->superAdmin();
        $staff = $this->staff([Permission::AUTOLOGIN_CUSTOMER, 'admin.show_customers']);
        $customer = $this->customer('password', true);
        $this->browse('POST', route('admin.login'), ['email' => $staff->email, 'password' => 'staff-password'])->assertRedirect();
        $this->browse('POST', route('admin.customers.autologin', $customer))->assertRedirect();
        $this->browse('GET', '/client/profile')->assertOk();
        $this->assertSame($customer->id, auth('web')->id());

        return [$staff, $customer];
    }

    private function assertCustomerAreaIsClosed(): void
    {
        $this->browse('GET', '/client/profile')->assertRedirect(route('login'));
        $this->assertNull(auth('web')->id());
        $this->assertFalse(app('session')->driver()->has('autologin_customer'));
    }

    public function test_customer_session_opened_by_staff_ends_when_the_staff_account_expires(): void
    {
        [$staff] = $this->openCustomerAsStaff();
        $staff->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->assertCustomerAreaIsClosed();
    }

    public function test_customer_session_opened_by_staff_ends_when_the_staff_account_is_deleted(): void
    {
        [$staff] = $this->openCustomerAsStaff();
        $staff->delete();

        $this->assertCustomerAreaIsClosed();
    }

    public function test_customer_session_opened_by_staff_ends_when_the_staff_password_changes(): void
    {
        [$staff] = $this->openCustomerAsStaff();
        $staff->forceFill(['password' => Hash::driver('bcrypt')->make('another-password')])->save();

        $this->assertCustomerAreaIsClosed();
    }

    public function test_staff_goes_back_from_the_customer_session_to_the_customer_page(): void
    {
        [$staff, $customer] = $this->openCustomerAsStaff();

        $this->browse('POST', route('admin.customers.logout'))->assertRedirect(route('admin.customers.show', $customer));
        $this->assertNull(auth('web')->id());
        $this->assertSame($staff->id, auth('admin')->id());
        // A second click has no customer to go back to.
        $this->browse('POST', route('admin.customers.logout'))->assertRedirect(route('admin.customers.index'));
    }
}
