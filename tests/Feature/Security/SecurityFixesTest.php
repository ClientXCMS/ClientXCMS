<?php

namespace Tests\Feature\Security;

use App\Helpers\EnvEditor;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Regression tests for the security fixes of this branch (2FA, .env writer, inbound webhook, API documentation,
 * throttling, banned e-mails, ticket attachments, PayPal IPN configuration, suspended service template).
 */
class SecurityFixesTest extends TestCase
{
    use RefreshDatabase;

    private function customerWith2fa(): Customer
    {
        $customer = $this->createCustomerModel();
        $customer->attachMetadata('2fa_secret', 'JBSWY3DPEHPK3PXP');

        return $customer->fresh();
    }

    public function test_pending_2fa_session_cannot_use_the_client_api(): void
    {
        $customer = $this->customerWith2fa();

        $this->actingAs($customer, 'web')
            ->withHeaders(['Referer' => 'http://localhost/client'])
            ->getJson('/api/client/profile')
            ->assertStatus(403)
            ->assertJson(['message' => 'Two-factor authentication required.']);
    }

    public function test_pending_2fa_session_is_sent_to_2fa_outside_client_area(): void
    {
        $customer = $this->customerWith2fa();

        $this->actingAs($customer, 'web')->get('/store')->assertRedirect(route('auth.2fa'));
    }

    public function test_customer_2fa_flag_does_not_count_for_staff(): void
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::first();
        $admin->attachMetadata('2fa_secret', 'JBSWY3DPEHPK3PXP');
        $customer = $this->customerWith2fa();

        // The customer side of the session passed 2FA...
        Session::put($customer->twoFactorSessionKey(), true);
        $this->assertTrue($customer->twoFactorVerified());
        // ...that must not validate the staff 2FA.
        $this->assertFalse($admin->fresh()->twoFactorVerified());
        $this->assertSame('2fa_verified_admin', $admin->twoFactorSessionKey());
        $this->assertSame('2fa_verified_web', $customer->twoFactorSessionKey());
    }

    public function test_env_editor_refuses_line_breaks_and_writes_literal_values(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($path, "SECRET=top\nMAIL_FROM_NAME=old\n");

        try {
            EnvEditor::updateEnv(['MAIL_FROM_NAME' => "x\nAPP_DEBUG=true"], $path);
            $this->fail('A line break must be refused');
        } catch (\InvalidArgumentException) {
        }
        $this->assertStringNotContainsString('APP_DEBUG', file_get_contents($path));

        EnvEditor::updateEnv(['MAIL_FROM_NAME' => 'L\'équipe "X" ${SECRET}'], $path);
        $parsed = \Dotenv\Dotenv::parse(file_get_contents($path));
        $this->assertSame('L\'équipe "X" ${SECRET}', $parsed['MAIL_FROM_NAME']);
        $this->assertSame('top', $parsed['SECRET']);
        @unlink($path);
    }

    public function test_inbound_webhook_is_closed_without_a_configured_token(): void
    {
        \App\Models\Admin\Setting::updateSettings(['helpdesk_inbound_webhook_token' => '']);

        $this->postJson('/api/client/webhooks/helpdesk/inbound-email', [
            'token' => '', 'sender' => 'someone@example.com', 'subject' => 'x', 'text' => 'y',
        ])->assertStatus(401);
    }

    public function test_api_documentation_is_staff_only(): void
    {
        $this->get('/docs/api-docs.json')->assertRedirect();
        $this->getJson('/docs/api-docs.json')->assertStatus(401);
    }

    public function test_registration_is_rate_limited(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/register', ['email' => "bot{$i}@example.com"]);
            auth('web')->logout();
        }
        $this->post('/register', ['email' => 'bot6@example.com'])->assertStatus(429);
    }

    public function test_banned_domain_is_case_insensitive(): void
    {
        \App\Models\Admin\Setting::updateSettings(['banned_emails' => 'banned.example']);
        $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

        $this->post('/register', [
            'email' => 'Attacker@BANNED.EXAMPLE', 'firstname' => 'A', 'lastname' => 'B', 'password' => 'Password123!@#',
            'password_confirmation' => 'Password123!@#', 'address' => 'x', 'city' => 'x', 'zipcode' => '1000',
            'country' => 'FR', 'region' => 'x', 'phone' => '+33600000000', 'accept_tos' => 1,
        ]);
        $this->assertFalse(Customer::where('email', 'attacker@banned.example')->exists());
    }

    public function test_ticket_attachment_keeps_a_real_extension(): void
    {
        \Storage::fake('local');
        $customer = $this->createCustomerModel();
        $ticket = new \App\Models\Helpdesk\SupportTicket;
        $ticket->forceFill(['customer_id' => $customer->id, 'subject' => 'x', 'priority' => 'low', 'department_id' => \App\Models\Helpdesk\SupportDepartment::create(['name' => 'x', 'description' => 'x', 'icon' => 'x'])->id])->save();
        $ticket->messages()->create(['message' => 'x', 'customer_id' => $customer->id]);

        $ticket->addAttachment(\Illuminate\Http\UploadedFile::fake()->image('screen.png'), $customer->id);

        $path = $ticket->attachments()->first()->path;
        $this->assertMatchesRegularExpression('/\.png$/', $path);
    }

    public function test_default_suspended_template_uses_the_closed_grammar(): void
    {
        $emails = file_get_contents(resource_path('emails.json'));
        $this->assertStringNotContainsString('@if(', $emails);
        $this->assertStringContainsString('{{#reason}}', $emails);
    }

    public function test_paypal_standard_reads_its_settings_from_config(): void
    {
        $source = file_get_contents(app_path('Core/Gateway/PayPalMethodType.php'));
        // env() returns null once the configuration is cached: every IPN was then ignored ("receiver mismatch").
        $this->assertStringNotContainsString("env('PAYPAL_EMAIL')", $source);
        $this->assertStringNotContainsString("\$_ENV['PAYPAL_SANDBOX']", $source);
    }
}
