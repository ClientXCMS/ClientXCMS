<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordTokenRevokeTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'Changed-Passw0rd-2026!';

    private function customer(): Customer
    {
        $customer = Customer::factory()->create(['remember_token' => 'old-remember-token']);
        $customer->createToken('other-device', ['client-api']);
        $customer->trustTwoFactorIp('192.0.2.10');

        return $customer;
    }

    public function test_password_change_keeps_the_current_token_and_revokes_other_access(): void
    {
        $customer = $this->customer();
        $current = $customer->createToken('client-api', ['client-api']);

        $this->withToken($current->plainTextToken)->putJson('/api/client/profile/password', [
            'current_password' => 'password', 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        $fresh = $customer->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertSame([$current->accessToken->id], $fresh->tokens()->pluck('id')->all());
        $this->assertSame([], $fresh->twoFactorTrustedIps());
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
    }

    public function test_password_reset_revokes_every_token_and_trusted_device(): void
    {
        $customer = $this->customer();
        $resetToken = Password::broker()->createToken($customer);

        $this->postJson('/api/client/auth/reset-password', [
            'token' => $resetToken, 'email' => $customer->email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertOk();

        $fresh = $customer->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertSame([], $fresh->twoFactorTrustedIps());
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
    }
}
