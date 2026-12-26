<?php

namespace Tests\Feature\Helpdesk;

use App\Models\Helpdesk\SupportDepartment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TicketWebhookLinkTest extends TestCase
{
    use RefreshDatabase;

    private function ticketLinkHostsFrom(string $host): array
    {
        config(['app.url' => 'https://billing.example.com']);
        setting()->set('helpdesk_webhook_url', 'https://192.0.2.10/hook');
        Http::fake();
        $customer = $this->createCustomerModel();
        $department = SupportDepartment::factory()->create();

        $this->actingAs($customer)->post($host.'/client/support/create', [
            'department_id' => $department->id,
            'subject' => 'Billing question',
            'content' => 'Hello, I have a question about my invoice.',
            'priority' => 'low',
        ])->assertRedirect();

        $path = rtrim(route('admin.helpdesk.tickets.show', 999, false), '9');
        $hosts = [];
        foreach (Http::recorded() as [$request]) {
            $body = json_encode($request->data(), JSON_UNESCAPED_SLASHES);
            preg_match_all('#https?://([^/"\s]+)'.preg_quote($path, '#').'#', $body, $matches);
            $hosts = array_merge($hosts, $matches[1]);
        }
        $this->assertNotEmpty($hosts, 'no webhook carrying a ticket link was sent');

        return array_values(array_unique($hosts));
    }

    public function test_ticket_link_in_webhook_points_to_the_application_url_whatever_the_host(): void
    {
        $this->assertSame(['billing.example.com'], $this->ticketLinkHostsFrom('http://other-site.example'));
    }

    public function test_ticket_link_in_webhook_points_to_the_application_url(): void
    {
        $this->assertSame(['billing.example.com'], $this->ticketLinkHostsFrom('https://billing.example.com'));
    }
}
