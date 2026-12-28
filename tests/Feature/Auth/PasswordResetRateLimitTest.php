<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordResetRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function assertLimitedAfter(int $allowed, callable $send): void
    {
        for ($i = 0; $i < $allowed; $i++) {
            $this->assertNotSame(429, $send($i)->status(), "request #{$i} must stay under the limit");
        }
        $this->assertSame(429, $send($allowed)->status());
    }

    public function test_client_reset_link_request_is_limited_to_five_per_window(): void
    {
        $this->assertLimitedAfter(5, function (int $i) {
            $response = $this->post(route('password.email'), ['email' => "user{$i}@example.com"]);
            if ($response->status() !== 429) {
                $response->assertRedirect()->assertSessionHas('success');
            }

            return $response;
        });
    }

    public function test_admin_reset_link_request_is_limited_to_five_per_window(): void
    {
        $this->assertLimitedAfter(5, function (int $i) {
            $response = $this->post(route('admin.password.email'), ['email' => "staff{$i}@example.com"]);
            if ($response->status() !== 429) {
                $response->assertRedirect()->assertSessionHas('success');
            }

            return $response;
        });
    }

    public function test_client_new_password_submission_is_limited_to_ten_per_window(): void
    {
        $this->assertLimitedAfter(10, function (int $i) {
            $response = $this->post(route('password.store'), [
                'token' => "token{$i}", 'email' => "user{$i}@example.com",
                'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123',
            ]);
            if ($response->status() !== 429) {
                $response->assertRedirect()->assertSessionHasErrors('email');
            }

            return $response;
        });
    }

    public function test_admin_new_password_submission_is_limited_to_ten_per_window(): void
    {
        $this->assertLimitedAfter(10, function (int $i) {
            $response = $this->post(route('admin.password.store'), [
                'token' => "token{$i}", 'email' => "staff{$i}@example.com",
                'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123',
            ]);
            if ($response->status() !== 429) {
                $response->assertRedirect()->assertSessionHasErrors('email');
            }

            return $response;
        });
    }

    public function test_client_reset_link_limit_still_holds_one_minute_later(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('password.email'), ['email' => "user{$i}@example.com"])->assertSessionHas('success');
        }
        $this->travel(61)->seconds();

        $this->post(route('password.email'), ['email' => 'user5@example.com'])->assertStatus(429);
    }
}
