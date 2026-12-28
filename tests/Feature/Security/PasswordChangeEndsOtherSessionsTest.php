<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * A password change or reset ends the other sessions of that account (per guard: a
 * session can hold the customer and the staff guard together) and revokes the
 * customer's API tokens. The session that changed the password stays signed in.
 */
class PasswordChangeEndsOtherSessionsTest extends TestCase
{
    use RefreshDatabase;

    private function freshClient(): void
    {
        app('auth')->forgetGuards();
        app('session')->driver()->flush();
        (function () {
            $this->cookies = [];
            $this->unencryptedCookies = [];
        })->call($this);
        $this->withoutVite();
    }

    private function sessionCookie($response): string
    {
        $name = $this->app['config']->get('session.cookie');
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie->getValue();
            }
        }
        $this->fail('no session cookie');
    }

    private function replay(string $cookie, string $url)
    {
        $this->freshClient();

        return $this->withUnencryptedCookie($this->app['config']->get('session.cookie'), $cookie)->get($url);
    }

    private function adminLogin(Admin $admin, string $password): string
    {
        $this->freshClient();
        $response = $this->post(route('admin.login'), ['email' => $admin->email, 'password' => $password]);
        $response->assertRedirect();
        $cookie = $this->sessionCookie($response);
        // One request in that session, as a browser would do after signing in.
        $this->replay($cookie, route('admin.dashboard'))->assertOk();

        return $cookie;
    }

    public function test_staff_password_change_ends_other_staff_sessions_but_not_the_current_one(): void
    {
        $admin = Admin::factory()->create(['password' => Hash::make('password')]);
        $old = $this->adminLogin($admin, 'password');
        $current = $this->adminLogin($admin, 'password');

        $this->freshClient();
        $this->withUnencryptedCookie($this->app['config']->get('session.cookie'), $current)->put(route('admin.profile.password'), [
            'current_password' => 'password',
            'password' => 'Changed-Passw0rd-2026',
            'password_confirmation' => 'Changed-Passw0rd-2026',
        ])->assertRedirect();
        $this->assertTrue(Hash::check('Changed-Passw0rd-2026', $admin->fresh()->password));

        $this->replay($old, route('admin.dashboard'))->assertRedirect();
        $this->replay($current, route('admin.dashboard'))->assertOk();
    }

    public function test_customer_password_change_ends_other_sessions_and_revokes_api_tokens(): void
    {
        $customer = Customer::factory()->create(['password' => 'OldPassword123!']);
        $token = $customer->createToken('client-api', ['client-api'])->plainTextToken;

        $login = function () use ($customer) {
            $this->freshClient();
            $response = $this->post(route('login'), ['email' => $customer->email, 'password' => 'OldPassword123!']);
            $response->assertRedirect();
            $cookie = $this->sessionCookie($response);
            $this->replay($cookie, route('front.profile.index'))->assertOk();

            return $cookie;
        };
        $old = $login();
        $current = $login();

        $this->freshClient();
        $this->withUnencryptedCookie($this->app['config']->get('session.cookie'), $current)->post('/client/profile/password', [
            'currentpassword' => 'OldPassword123!',
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ])->assertRedirect(route('front.profile.index'));
        $this->assertTrue(Hash::check('NewPassword456!', $customer->fresh()->password));

        $this->replay($old, route('front.profile.index'))->assertRedirect();
        $this->replay($current, route('front.profile.index'))->assertOk();

        $this->assertSame(0, $customer->fresh()->tokens()->count());
        $this->freshClient();
        $this->withToken($token)->getJson('/api/client/profile')->assertUnauthorized();
    }

    public function test_customer_password_reset_revokes_api_tokens_and_remember_token(): void
    {
        $customer = Customer::factory()->create(['password' => 'OldPassword123!', 'remember_token' => 'old-remember-token']);
        $customer->createToken('client-api', ['client-api']);
        $resetToken = Password::broker()->createToken($customer);

        $this->freshClient();
        $this->post(route('password.store'), [
            'token' => $resetToken,
            'email' => $customer->email,
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ])->assertRedirect(route('login'));

        $fresh = $customer->fresh();
        $this->assertTrue(Hash::check('NewPassword456!', $fresh->password));
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
    }

    public function test_a_staff_password_change_does_not_end_the_customer_session_held_by_the_same_browser(): void
    {
        $customer = Customer::factory()->create(['password' => 'OldPassword123!']);
        $admin = Admin::factory()->create(['password' => Hash::make('password')]);
        $this->freshClient();
        $this->post(route('login'), ['email' => $customer->email, 'password' => 'OldPassword123!'])->assertRedirect();
        $response = $this->post(route('admin.login'), ['email' => $admin->email, 'password' => 'password']);
        $cookie = $this->sessionCookie($response);
        $this->replay($cookie, route('front.profile.index'))->assertOk();

        // The staff password changes elsewhere: only the admin guard of this session ends.
        $admin->forceFill(['password' => Hash::make('Other-Passw0rd-2026')])->save();
        $this->replay($cookie, route('admin.dashboard'))->assertRedirect();
        $this->replay($cookie, route('front.profile.index'))->assertOk();
    }
}
