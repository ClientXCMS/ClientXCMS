<?php

namespace Tests\Feature\Core\Gateway;

use App\Core\Environment\RuntimeEnvironment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class PayPalSandboxDefaultTest extends TestCase
{
    use RefreshDatabase;

    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->saved = [getenv('PAYPAL_SANDBOX'), $_ENV['PAYPAL_SANDBOX'] ?? null, $_SERVER['PAYPAL_SANDBOX'] ?? null];
        putenv('PAYPAL_SANDBOX');
        unset($_ENV['PAYPAL_SANDBOX'], $_SERVER['PAYPAL_SANDBOX']);
        // The runtime env migration imported .env.testing's value into the settings.
        app('settings')->set('env_paypal_sandbox', null);
    }

    protected function tearDown(): void
    {
        [$process, $env, $server] = $this->saved;
        if ($process !== false) {
            putenv('PAYPAL_SANDBOX='.$process);
        }
        if ($env !== null) {
            $_ENV['PAYPAL_SANDBOX'] = $env;
        }
        if ($server !== null) {
            $_SERVER['PAYPAL_SANDBOX'] = $server;
        }
        parent::tearDown();
    }

    public function test_forms_show_live_mode_when_the_sandbox_flag_is_unset(): void
    {
        $this->assertFalse(RuntimeEnvironment::flag('PAYPAL_SANDBOX'));

        foreach (['paypal', 'paypalexpresscheckout'] as $view) {
            $html = view('admin.settings.store.gateways.'.$view, ['errors' => new ViewErrorBag])->render();

            $this->assertStringContainsString('<option value="live" selected', $html, $view);
            $this->assertStringNotContainsString('<option value="sandbox" selected', $html, $view);
        }
    }
}
