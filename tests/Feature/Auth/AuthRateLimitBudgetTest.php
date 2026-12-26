<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthRateLimitBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function requestResetLink(int $i, string $route = 'password.email'): TestResponse
    {
        return $this->post(route($route), ['email' => "user{$i}@example.com"]);
    }

    private function register(int $i): TestResponse
    {
        return $this->post('/register', ['email' => "new{$i}@example.com"]);
    }

    private function touchAnotherLimitedRoute(): void
    {
        $this->postJson(route('api.client.auth.login'), ['email' => 'nobody@example.com', 'password' => 'x'])->assertStatus(422);
    }

    public function test_reset_link_can_be_requested_on_a_fresh_start(): void
    {
        $this->requestResetLink(0)->assertRedirect()->assertSessionHas('success');
        $this->requestResetLink(0, 'admin.password.email')->assertRedirect()->assertSessionHas('success');
    }

    public function test_registration_attempts_keep_the_reset_link_budget_intact(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->register($i)->status());
        }

        $this->requestResetLink(0)->assertSessionHas('success');
        $this->requestResetLink(0, 'admin.password.email')->assertSessionHas('success');
    }

    public static function passwordResetRoutes(): array
    {
        return [
            'client reset link' => ['password.email', 5],
            'staff reset link' => ['admin.password.email', 5],
            'client new password' => ['password.store', 10],
            'staff new password' => ['admin.password.store', 10],
        ];
    }

    #[DataProvider('passwordResetRoutes')]
    public function test_password_reset_window_stays_ten_minutes_after_another_limited_route(string $route, int $budget): void
    {
        $submit = fn (int $i) => $this->post(route($route), [
            'token' => "token{$i}", 'email' => "user{$i}@example.com",
            'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123',
        ]);
        $this->touchAnotherLimitedRoute();
        for ($i = 0; $i < $budget; $i++) {
            $this->assertNotSame(429, $submit($i)->status());
        }
        $this->travel(61)->seconds();

        $submit($budget)->assertStatus(429);
    }

    public function test_registration_window_stays_ten_minutes_after_another_limited_route(): void
    {
        $this->touchAnotherLimitedRoute();
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->register($i)->status());
        }
        $this->travel(61)->seconds();

        $this->register(5)->assertStatus(429);
    }

    public function test_client_api_reset_link_shares_the_web_form_budget(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->requestResetLink($i)->assertSessionHas('success');
        }
        for ($i = 3; $i < 5; $i++) {
            $this->postJson(route('api.client.auth.forgot-password'), ['email' => "user{$i}@example.com"])->assertOk();
        }

        $this->postJson(route('api.client.auth.forgot-password'), ['email' => 'user5@example.com'])->assertStatus(429);
    }

    public function test_client_api_registration_shares_the_web_form_budget(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotSame(429, $this->register($i)->status());
        }

        $this->postJson(route('api.client.auth.register'), ['email' => 'new5@example.com'])->assertStatus(429);
    }

    public function test_client_api_new_password_submission_is_limited_to_ten_per_ten_minutes(): void
    {
        $submit = fn (int $i) => $this->postJson(route('api.client.auth.reset-password'), [
            'token' => "token{$i}", 'email' => "user{$i}@example.com",
            'password' => 'ValidPassword123', 'password_confirmation' => 'ValidPassword123',
        ]);
        for ($i = 0; $i < 10; $i++) {
            $submit($i)->assertStatus(422);
        }
        $this->travel(61)->seconds();

        $submit(10)->assertStatus(429);
    }
}
