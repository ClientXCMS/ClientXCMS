<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The password reset link must point to APP_URL, whatever Host header the
 * (unauthenticated) request that asked for it carried.
 */
class PasswordResetLinkHostTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The mailer may come from the settings copied out of the local .env (sendmail...): the array transport is
        // required to read the sent messages back.
        config(['mail.default' => 'array']);
        app('mail.manager')->purge();
    }

    private function lastMailBody(): string
    {
        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertNotEmpty($messages, 'no mail was sent: '.\Cache::get('notification_error'));
        $message = $messages->last()->getOriginalMessage();

        return (string) ($message->getHtmlBody() ?: $message->getTextBody());
    }

    public function test_customer_reset_link_ignores_a_forged_host(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $victim = Customer::factory()->create(['email' => 'victim@example.test']);

        $this->post('http://evil.example/forgot-password', ['email' => $victim->email]);

        $body = $this->lastMailBody();
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringContainsString('https://billing.example.com/reset-password/', $body);
    }

    public function test_staff_reset_link_ignores_a_forged_host(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();

        $this->post('http://evil.example/'.admin_prefix('forgot-password'), ['email' => $admin->email]);

        $body = $this->lastMailBody();
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringContainsString('https://billing.example.com/'.admin_prefix('reset-password/'), $body);
    }

    public function test_reset_link_ignores_a_forged_host_while_app_url_is_the_localhost_placeholder(): void
    {
        config(['app.url' => 'http://localhost']);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $victim = Customer::factory()->create(['email' => 'victim@example.test']);

        $this->post('http://evil.example/forgot-password', ['email' => $victim->email]);

        $body = $this->lastMailBody();
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringContainsString('http://localhost/reset-password/', $body);
    }

    public function test_reset_link_with_a_trailing_slash_in_app_url(): void
    {
        config(['app.url' => 'https://billing.example.com/']);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $victim = Customer::factory()->create(['email' => 'victim@example.test']);

        $this->post('http://evil.example/forgot-password', ['email' => $victim->email]);

        $body = $this->lastMailBody();
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringContainsString('https://billing.example.com/reset-password/', $body);
        $this->assertStringNotContainsString('https://billing.example.com//', $body);
    }

    public function test_reset_link_keeps_the_sub_path_of_app_url(): void
    {
        config(['app.url' => 'https://example.com/billing']);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $victim = Customer::factory()->create(['email' => 'victim@example.test']);
        $admin = Admin::first();

        $this->post('http://evil.example/forgot-password', ['email' => $victim->email]);
        $body = $this->lastMailBody();
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringContainsString('https://example.com/billing/reset-password/', $body);

        $this->post('http://evil.example/'.admin_prefix('forgot-password'), ['email' => $admin->email]);
        $body = $this->lastMailBody();
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringContainsString('https://example.com/billing/'.admin_prefix('reset-password/'), $body);
    }
}
