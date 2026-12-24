<?php

namespace Tests\Feature\Security;

use App\Core\License\License;
use App\Core\License\LicenseGateway;
use App\Helpers\EnvEditor;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Mockery;
use Tests\TestCase;

/**
 * Regression tests for the security fixes of this branch (2FA, .env writer, API documentation,
 * throttling, ticket attachments, suspended service template).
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

    public function test_pending_2fa_staff_session_cannot_use_staff_routes_outside_the_admin_prefix(): void
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::first();
        $admin->attachMetadata('2fa_secret', 'JBSWY3DPEHPK3PXP');
        $exchanged = [];
        $gateway = Mockery::mock(LicenseGateway::class);
        $gateway->shouldReceive('getLicense')->andReturn(Mockery::mock(License::class));
        $gateway->shouldReceive('hasExpiredFile')->andReturn(false);
        $gateway->shouldReceive('isLinked')->andReturn(true);
        $gateway->shouldReceive('getAccessToken')->andReturnUsing(function (string $code) use (&$exchanged) {
            $exchanged[] = $code;

            return ['error_description' => 'probe'];
        });
        $this->app->instance('license', $gateway);

        // 2FA pending: sent to the staff 2FA screen, the license code is never exchanged.
        $this->actingAs($admin, 'admin')->get('/licensing/return?code=pending-code')->assertRedirect(route('admin.auth.2fa'));
        $this->assertSame([], $exchanged);
        $this->actingAs($admin, 'admin')->get('/docs/api-docs.json')->assertRedirect(route('admin.auth.2fa'));
        // The public site stays readable.
        $this->withoutVite();
        $this->actingAs($admin, 'admin')->get(route('front.store.index'))->assertOk();

        // 2FA completed: the licensing return still works.
        $admin->markTwoFactorStep();
        $this->actingAs($admin, 'admin')->get('/licensing/return?code=verified-code');
        $this->assertSame(['verified-code'], $exchanged);
    }

    public function test_customer_2fa_flag_does_not_count_for_staff(): void
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::first();
        $admin->attachMetadata('2fa_secret', 'JBSWY3DPEHPK3PXP');
        $customer = $this->customerWith2fa();

        // The customer side of the session passed 2FA...
        $customer->markTwoFactorStep();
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
}
