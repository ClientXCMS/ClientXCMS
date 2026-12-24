<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginCaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        setting()->set('captcha_driver', 'recaptcha');
    }

    public function test_login_without_captcha_is_refused(): void
    {
        $customer = Customer::factory()->create();

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertSessionHas('error', __('auth.captcha.invalid'));
        $this->assertGuest();
    }

    public function test_login_without_captcha_is_refused_whatever_the_path_encoding(): void
    {
        $customer = Customer::factory()->create();

        $this->post('/%6Cogin', ['email' => $customer->email, 'password' => 'password'])
            ->assertSessionHas('error', __('auth.captcha.invalid'));
        $this->assertGuest();
    }
}
