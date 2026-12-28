<?php

namespace Tests\Feature\Client;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SupportTicketStatusRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK = 'https://203.0.113.10/hook';

    private const BUDGET = 6;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Setting::updateSettings(['helpdesk_webhook_url' => self::WEBHOOK]);
    }

    private function ticket(Customer $customer): SupportTicket
    {
        $department = SupportDepartment::create(['name' => 'Support', 'description' => 'Support', 'icon' => 'bi bi-question']);
        $ticket = new SupportTicket;
        $ticket->forceFill(['customer_id' => $customer->id, 'subject' => 'Subject', 'priority' => 'low', 'department_id' => $department->id, 'status' => SupportTicket::STATUS_OPEN])->save();
        $ticket->messages()->create(['message' => 'Message', 'customer_id' => $customer->id]);

        return $ticket;
    }

    private function closedNotifications(): int
    {
        return Http::recorded()
            ->filter(fn (array $pair) => $pair[0]->url() === self::WEBHOOK && ($pair[0]->data()['payload']['action'] ?? null) === 'helpdesk_closed')
            ->count();
    }

    private function useAllStatusChanges(Customer $customer, SupportTicket $ticket): void
    {
        for ($i = 0; $i < self::BUDGET / 2; $i++) {
            $this->actingAs($customer, 'web')->delete(route('front.support.close', $ticket))->assertRedirect(route('front.support.index'));
            $this->actingAs($customer, 'web')->post(route('front.support.reopen', $ticket))->assertRedirect(route('front.support.index'));
        }
    }

    public function test_closing_a_ticket_notifies_the_staff_webhook_once(): void
    {
        $customer = Customer::factory()->create();

        $this->actingAs($customer, 'web')->delete(route('front.support.close', $this->ticket($customer)))->assertRedirect(route('front.support.index'));

        $this->assertSame(1, $this->closedNotifications());
    }

    public function test_ticket_status_changes_are_limited_per_customer(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);
        $this->useAllStatusChanges($customer, $ticket);

        $this->actingAs($customer, 'web')->delete(route('front.support.close', $ticket))->assertStatus(429);

        $this->assertSame(self::BUDGET / 2, $this->closedNotifications());
        $this->assertFalse($ticket->fresh()->isClosed());
    }

    public function test_client_api_shares_the_ticket_status_budget(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);
        $this->useAllStatusChanges($customer, $ticket);

        $token = $customer->createToken('client-api', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->postJson('/api/client/tickets/'.$ticket->id.'/close')
            ->assertStatus(429);

        $this->assertSame(self::BUDGET / 2, $this->closedNotifications());
    }

    public function test_client_api_reopen_shares_the_ticket_status_budget(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);
        $ticket->close('customer', $customer->id);
        $headers = ['Authorization' => 'Bearer '.$customer->createToken('client-api', ['*'])->plainTextToken];
        $reopen = function () use ($ticket, $headers) {
            $this->app['auth']->forgetGuards();

            return $this->postJson('/api/client/tickets/'.$ticket->id.'/reopen', [], $headers);
        };

        $reopen()->assertOk();
        for ($i = 1; $i < self::BUDGET / 2; $i++) {
            $this->actingAs($customer, 'web')->delete(route('front.support.close', $ticket))->assertRedirect(route('front.support.index'));
            $this->actingAs($customer, 'web')->post(route('front.support.reopen', $ticket))->assertRedirect(route('front.support.index'));
        }
        $this->actingAs($customer, 'web')->delete(route('front.support.close', $ticket))->assertRedirect(route('front.support.index'));

        $reopen()->assertStatus(429);
        $this->assertTrue($ticket->fresh()->isClosed());
    }
}
