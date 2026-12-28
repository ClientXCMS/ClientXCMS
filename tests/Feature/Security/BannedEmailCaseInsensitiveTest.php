<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BannedEmailCaseInsensitiveTest extends TestCase
{
    use RefreshDatabase;

    private function payload(string $email): array
    {
        return [
            'firstname' => 'Test', 'lastname' => 'User', 'zipcode' => '59100', 'region' => 'Nord', 'country' => 'FR',
            'email' => $email, 'address' => 'test', 'city' => 'test', 'phone' => '0176010380',
            'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123',
        ];
    }

    public function test_web_registration_accepts_an_address_outside_the_banned_list(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example,Blocked@Example.com']);

        Notification::fake();
        $this->post('/register', $this->payload('Someone@ALLOWED.EXAMPLE'))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->confirmRegistration('someone@allowed.example');

        $this->assertTrue(Customer::where('email', 'someone@allowed.example')->exists());
    }

    public function test_web_registration_refuses_a_banned_domain_whatever_its_case(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        $this->post('/register', $this->payload('Someone@BANNED.EXAMPLE'))->assertSessionHasNoErrors()->assertSessionHas('error');

        $this->assertFalse(Customer::where('email', 'someone@banned.example')->exists());
        $this->assertGuest('web');
    }

    public function test_web_registration_refuses_a_banned_address_listed_in_another_case(): void
    {
        Setting::updateSettings(['banned_emails' => 'Blocked@Example.com']);

        $this->post('/register', $this->payload('blocked@example.com'))->assertSessionHasNoErrors()->assertSessionHas('error');

        $this->assertFalse(Customer::where('email', 'blocked@example.com')->exists());
    }

    public function test_api_registration_accepts_an_address_outside_the_banned_list(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example,Blocked@Example.com']);

        Notification::fake();
        $this->postJson('/api/client/auth/register', $this->payload('Someone@ALLOWED.EXAMPLE'))->assertStatus(202);
        $this->confirmRegistration('someone@allowed.example');

        $this->assertTrue(Customer::where('email', 'someone@allowed.example')->exists());
    }

    public function test_api_registration_refuses_a_banned_domain_whatever_its_case(): void
    {
        Setting::updateSettings(['banned_emails' => 'banned.example']);

        $this->postJson('/api/client/auth/register', $this->payload('Someone@BANNED.EXAMPLE'))->assertStatus(403);

        $this->assertFalse(Customer::where('email', 'someone@banned.example')->exists());
    }

    public function test_api_registration_refuses_a_banned_address_listed_in_another_case(): void
    {
        Setting::updateSettings(['banned_emails' => 'Blocked@Example.com']);

        $this->postJson('/api/client/auth/register', $this->payload('blocked@example.com'))->assertStatus(403);

        $this->assertFalse(Customer::where('email', 'blocked@example.com')->exists());
    }
}
