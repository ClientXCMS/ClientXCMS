<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PasswordResetResponseTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'N3w-Passw0rd-Long!';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
    }

    public function test_customer_reset_with_a_wrong_token_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $customer = Customer::factory()->create(['email' => 'known@example.com']);

        $unknown = $this->outcome($this->post('/reset-password', $this->payload('nobody@example.com')));
        $known = $this->outcome($this->post('/reset-password', $this->payload($customer->email)));

        $this->assertSame(['email' => [__('passwords.token')]], $known['errors']);
        $this->assertSame($known, $unknown);
    }

    public function test_staff_reset_with_a_wrong_token_answers_the_same_whether_the_email_has_an_account_or_not(): void
    {
        $admin = Admin::factory()->create(['email' => 'staff@example.com']);

        $unknown = $this->outcome($this->post('/'.admin_prefix().'/reset-password', $this->payload('nobody@example.com')));
        $known = $this->outcome($this->post('/'.admin_prefix().'/reset-password', $this->payload($admin->email)));

        $this->assertSame(['email' => [__('passwords.token')]], $known['errors']);
        $this->assertSame($known, $unknown);
    }

    public function test_customer_reset_with_a_valid_token_changes_the_password(): void
    {
        $customer = Customer::factory()->create();
        $token = Password::broker()->createToken($customer);

        $this->post('/reset-password', ['token' => $token] + $this->payload($customer->email))->assertRedirect(route('login'));

        $this->assertTrue(Hash::check(self::PASSWORD, $customer->fresh()->password));
    }

    private function payload(string $email): array
    {
        return ['token' => str_repeat('a', 64), 'email' => $email, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }

    private function outcome(TestResponse $response): array
    {
        $outcome = [
            'status' => $response->status(),
            'location' => $response->headers->get('Location'),
            'errors' => app('session.store')->get('errors')?->getBag('default')->toArray() ?? [],
        ];
        $this->flushSession();

        return $outcome;
    }
}
