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

    public function test_captcha_is_asked_when_the_url_names_the_front_controller(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        $server = ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php')];
        $customer = Customer::factory()->create();

        foreach (['/index.php/login', '/index.php/%6Cogin', '/login/'] as $path) {
            $this->withServerVariables($server)->call('POST', 'http://localhost'.$path, ['email' => $customer->email, 'password' => 'password'])
                ->assertRedirect()->assertSessionHas('error', __('auth.captcha.invalid'));
            $this->assertGuest();
            $this->flushSession();
        }
        foreach (['register', 'forgot-password', admin_prefix('login'), admin_prefix('forgot-password')] as $path) {
            $this->withServerVariables($server)->call('POST', 'http://localhost/index.php/'.$path)
                ->assertRedirect()->assertSessionHas('error', __('auth.captcha.invalid'));
            $this->flushSession();
        }
    }

    public function test_login_works_without_a_captcha_driver(): void
    {
        setting()->set('captcha_driver', 'none');
        $customer = Customer::factory()->create();

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($customer, 'web');
    }
}
