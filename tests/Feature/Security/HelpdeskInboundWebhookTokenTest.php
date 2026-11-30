<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Helpdesk\SupportDepartment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The inbound e-mail webhook token must derive from config('app.key') (env() is null with a cached
 * configuration, which made the token a public constant), and that public constant is never accepted.
 */
class HelpdeskInboundWebhookTokenTest extends TestCase
{
    use RefreshDatabase;

    private function sendInboundEmail(string $token)
    {
        Customer::factory()->create(['email' => 'client@example.test']);
        SupportDepartment::create(['name' => 'Support', 'description' => 'Main support']);

        return $this->withHeader('X-Helpdesk-Webhook-Token', $token)
            ->postJson('/api/client/webhooks/helpdesk/inbound-email', [
                'from' => 'Client Test <client@example.test>',
                'recipient' => 'support@clientxcms.test',
                'subject' => 'Change my e-mail',
                'stripped-text' => 'Please change my account e-mail.',
            ]);
    }

    public function test_default_token_derives_from_the_configured_app_key_and_works(): void
    {
        $this->assertNotSame('', (string) config('app.key'));
        $expected = substr(hash('sha256', (string) config('app.key')), 0, 32);
        $this->assertSame($expected, (string) setting('helpdesk_inbound_webhook_token'));

        $this->sendInboundEmail($expected)->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseHas('support_tickets', ['subject' => 'Change my e-mail']);
    }

    public function test_the_public_cached_config_token_is_refused_even_when_saved(): void
    {
        $leaked = substr(hash('sha256', 'clientxcms'), 0, 32); // 0df141a96cabb5594657ef094514fa56
        Setting::updateSettings('helpdesk_inbound_webhook_token', $leaked);

        $this->sendInboundEmail($leaked)->assertUnauthorized();
        $this->assertDatabaseMissing('support_tickets', ['subject' => 'Change my e-mail']);
    }

    public function test_an_empty_token_is_refused(): void
    {
        Setting::updateSettings('helpdesk_inbound_webhook_token', '');

        $this->sendInboundEmail('')->assertUnauthorized();
        $this->assertDatabaseMissing('support_tickets', ['subject' => 'Change my e-mail']);
    }
}
