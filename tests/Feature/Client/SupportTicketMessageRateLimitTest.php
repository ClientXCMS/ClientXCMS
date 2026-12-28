<?php

namespace Tests\Feature\Client;

use App\Models\Account\Customer;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SupportTicketMessageRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET = 6;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    private function ticket(Customer $customer): SupportTicket
    {
        $department = SupportDepartment::create(['name' => 'Support', 'description' => 'Support', 'icon' => 'bi bi-question']);
        $ticket = new SupportTicket;
        $ticket->forceFill(['customer_id' => $customer->id, 'subject' => 'Subject', 'priority' => 'low', 'department_id' => $department->id, 'status' => SupportTicket::STATUS_OPEN])->save();
        $ticket->messages()->create(['message' => 'Message', 'customer_id' => $customer->id]);

        return $ticket;
    }

    private function webReply(Customer $customer, SupportTicket $ticket): TestResponse
    {
        return $this->actingAs($customer, 'web')->post(route('front.support.reply', $ticket), ['content' => 'A reply message']);
    }

    private function api(Customer $customer): static
    {
        $token = $customer->createToken('client-api', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    public function test_customer_can_reply_through_the_client_api(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);

        $this->api($customer)->postJson('/api/client/tickets/'.$ticket->id.'/reply', ['content' => 'A reply message'])->assertOk();

        $this->assertSame(2, $ticket->messages()->count());
    }

    public function test_client_api_reply_shares_the_web_form_budget(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->webReply($customer, $ticket)->assertRedirect();
        }

        $this->api($customer)->postJson('/api/client/tickets/'.$ticket->id.'/reply', ['content' => 'A reply message'])->assertStatus(429);

        $this->assertSame(1 + self::BUDGET, $ticket->messages()->count());
    }

    public function test_client_api_messages_use_up_the_web_form_budget(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);
        $api = $this->api($customer);
        for ($i = 0; $i < self::BUDGET; $i++) {
            $api->postJson('/api/client/tickets/'.$ticket->id.'/reply', ['content' => 'A reply message'])->assertOk();
        }
        $api->postJson('/api/client/tickets', [
            'department_id' => $ticket->department_id, 'priority' => 'low', 'subject' => 'Subject', 'content' => 'A new ticket',
        ])->assertStatus(429);

        $this->webReply($customer, $ticket)->assertStatus(429);
        $this->actingAs($customer, 'web')->post('/client/support/create', [
            'department_id' => $ticket->department_id, 'priority' => 'low', 'subject' => 'Subject', 'content' => 'A new ticket',
        ])->assertStatus(429);
        $this->assertSame(1 + self::BUDGET, $ticket->messages()->count());
        $this->assertSame(1, SupportTicket::count());
    }
}
