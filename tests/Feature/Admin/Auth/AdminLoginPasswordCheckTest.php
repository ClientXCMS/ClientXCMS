<?php

namespace Tests\Feature\Admin\Auth;

use App\Models\Admin\Admin;
use App\Services\Auth\DummyPasswordHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminLoginPasswordCheckTest extends TestCase
{
    use RefreshDatabase;

    private HashManager $hasher;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        Admin::factory()->create(['email' => 'staff@example.com', 'password' => Hash::make('Correct-Passw0rd!')]);
        DummyPasswordHash::get();
        $this->hasher = new class($this->app) extends HashManager
        {
            public int $checks = 0;

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                $this->checks++;

                return parent::check($value, $hashedValue, $options);
            }
        };
        Hash::swap($this->hasher);
    }

    public function test_unknown_staff_email_costs_one_password_check_like_a_known_one(): void
    {
        $this->post('/'.admin_prefix().'/login', ['email' => 'nobody@example.com', 'password' => 'Wrong-Passw0rd!'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest('admin');
        $this->assertSame(1, $this->hasher->checks);
    }

    public function test_known_staff_email_with_a_wrong_password_costs_one_password_check(): void
    {
        $this->post('/'.admin_prefix().'/login', ['email' => 'staff@example.com', 'password' => 'Wrong-Passw0rd!'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest('admin');
        $this->assertSame(1, $this->hasher->checks);
    }

    public function test_unknown_staff_email_is_refused_even_if_the_password_matches_the_dummy_hash(): void
    {
        \Cache::forever('auth.dummy_password_hash', Hash::make('matches-dummy'));

        $this->post('/'.admin_prefix().'/login', ['email' => 'nobody@example.com', 'password' => 'matches-dummy'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest('admin');
    }

    public function test_staff_with_the_right_password_signs_in(): void
    {
        $this->post('/'.admin_prefix().'/login', ['email' => 'staff@example.com', 'password' => 'Correct-Passw0rd!']);

        $this->assertAuthenticated('admin');
    }
}
