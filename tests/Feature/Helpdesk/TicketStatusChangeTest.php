<?php

namespace Tests\Feature\Helpdesk;

use App\Events\Helpdesk\HelpdeskTicketClosedEvent;
use App\Events\Helpdesk\HelpdeskTicketReopenEvent;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TicketStatusChangeTest extends TestCase
{
    use RefreshDatabase;

    private function ticket(Customer $customer, string $status = SupportTicket::STATUS_OPEN): SupportTicket
    {
        $department = SupportDepartment::create(['name' => 'Support', 'description' => 'Support', 'icon' => 'bi bi-question']);
        $ticket = new SupportTicket;
        $ticket->forceFill([
            'customer_id' => $customer->id,
            'subject' => 'Subject',
            'priority' => 'low',
            'department_id' => $department->id,
            'status' => $status,
            'closed_at' => $status === SupportTicket::STATUS_CLOSED ? now()->subHour() : null,
        ])->save();
        $ticket->messages()->create(['message' => 'Message', 'customer_id' => $customer->id]);
        Event::fake([HelpdeskTicketClosedEvent::class, HelpdeskTicketReopenEvent::class]);
        $this->travel(1)->minutes();

        return $ticket;
    }

    private function reopenLogs(SupportTicket $ticket): int
    {
        return ActionLog::where('action', ActionLog::TICKET_REOPENED)->where('model_id', $ticket->id)->count();
    }

    private function clientApi(Customer $customer, string $method, string $uri): TestResponse
    {
        $this->travel(1)->minutes();
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, [], ['Authorization' => 'Bearer '.$customer->createToken('client-api', ['*'])->plainTextToken]);
    }

    public function test_closing_a_ticket_twice_on_the_site_notifies_once_and_says_it_is_already_closed(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);

        $this->actingAs($customer, 'web')->delete(route('front.support.close', $ticket))->assertSessionHas('success', __('helpdesk.support.ticket_closed'));
        $this->travel(1)->minutes();
        $this->actingAs($customer, 'web')->delete(route('front.support.close', $ticket))
            ->assertRedirect(route('front.support.index'))
            ->assertSessionHas('error', __('helpdesk.support.ticket_already_closed'));

        Event::assertDispatchedTimes(HelpdeskTicketClosedEvent::class, 1);
        $this->assertSame(1, ActionLog::where('action', ActionLog::TICKET_CLOSED)->where('model_id', $ticket->id)->count());
        $this->assertTrue($ticket->fresh()->updated_at->greaterThan($ticket->updated_at));
    }

    public function test_closing_a_ticket_twice_by_the_client_api_notifies_once_and_answers_conflict(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);

        $this->clientApi($customer, 'POST', '/api/client/tickets/'.$ticket->id.'/close')->assertOk();
        $this->clientApi($customer, 'POST', '/api/client/tickets/'.$ticket->id.'/close')
            ->assertStatus(409)
            ->assertExactJson(['error' => __('helpdesk.support.ticket_already_closed')]);

        Event::assertDispatchedTimes(HelpdeskTicketClosedEvent::class, 1);
    }

    public function test_staff_closing_a_ticket_twice_notifies_once(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.close', $ticket))->assertSessionHas('success', __('helpdesk.support.ticket_closed'));
        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.close', $ticket))->assertRedirect();

        Event::assertDispatchedTimes(HelpdeskTicketClosedEvent::class, 1);
        $this->assertSoftDeleted('support_tickets', ['id' => $ticket->id]);
    }

    public function test_application_api_closing_an_already_closed_ticket_does_not_notify_again(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer, SupportTicket::STATUS_CLOSED);

        $this->performAction('POST', '/api/application/tickets/'.$ticket->id.'/close', ['tickets:close'])->assertStatus(400);

        Event::assertNotDispatched(HelpdeskTicketClosedEvent::class);
    }

    public function test_a_stale_copy_of_a_ticket_cannot_close_or_reopen_it_a_second_time(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);
        $stale = SupportTicket::find($ticket->id);

        $this->assertTrue($ticket->close('customer', $customer->id));
        $this->travel(1)->minutes();
        $this->assertFalse($stale->close('admin'));
        $this->assertTrue($stale->isClosed());
        $this->assertSame('customer', $stale->closed_by);

        $other = SupportTicket::find($ticket->id);
        $this->assertTrue($ticket->reopen());
        $this->travel(1)->minutes();
        $this->assertFalse($other->reopen());
        $this->assertFalse($other->isClosed());

        Event::assertDispatchedTimes(HelpdeskTicketClosedEvent::class, 1);
        Event::assertDispatchedTimes(HelpdeskTicketReopenEvent::class, 1);
    }

    public function test_reopening_an_open_ticket_on_the_site_shows_a_message(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);

        $this->actingAs($customer, 'web')->from(route('front.support.show', $ticket))->post(route('front.support.reopen', $ticket))
            ->assertRedirect(route('front.support.show', $ticket))
            ->assertSessionHas('error', __('helpdesk.support.ticket_not_closed'));

        Event::assertNotDispatched(HelpdeskTicketReopenEvent::class);
        $this->assertSame(0, $this->reopenLogs($ticket));
    }

    public function test_reopening_an_open_ticket_by_the_client_api_answers_conflict(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);

        $this->clientApi($customer, 'POST', '/api/client/tickets/'.$ticket->id.'/reopen')
            ->assertStatus(409)
            ->assertExactJson(['error' => __('helpdesk.support.ticket_not_closed')]);

        Event::assertNotDispatched(HelpdeskTicketReopenEvent::class);
        $this->assertSame(0, $this->reopenLogs($ticket));
    }

    public function test_staff_reopening_an_open_ticket_shows_a_message(): void
    {
        $customer = Customer::factory()->create();
        $ticket = $this->ticket($customer);

        $this->performAdminAction('POST', route('admin.helpdesk.tickets.reopen', $ticket))
            ->assertRedirect(route('admin.helpdesk.tickets.show', $ticket))
            ->assertSessionHas('error', __('helpdesk.support.ticket_not_closed'));

        Event::assertNotDispatched(HelpdeskTicketReopenEvent::class);
        $this->assertSame(0, $this->reopenLogs($ticket));
    }

    public function test_a_closed_ticket_is_reopened_once_on_every_channel(): void
    {
        $customer = Customer::factory()->create();
        $web = $this->ticket($customer, SupportTicket::STATUS_CLOSED);
        $api = $this->ticket($customer, SupportTicket::STATUS_CLOSED);
        $staff = $this->ticket($customer, SupportTicket::STATUS_CLOSED);

        $this->actingAs($customer, 'web')->post(route('front.support.reopen', $web))->assertSessionHas('success', __('helpdesk.support.ticket_reopened'));
        $this->clientApi($customer, 'POST', '/api/client/tickets/'.$api->id.'/reopen')->assertOk();
        $this->performAdminAction('POST', route('admin.helpdesk.tickets.reopen', $staff))->assertSessionHas('success', __('helpdesk.support.ticket_reopened'));

        Event::assertDispatchedTimes(HelpdeskTicketReopenEvent::class, 3);
        foreach ([$web, $api, $staff] as $ticket) {
            $this->assertFalse($ticket->fresh()->isClosed());
            $this->assertTrue($ticket->fresh()->updated_at->greaterThan($ticket->updated_at));
            $this->assertSame(1, $this->reopenLogs($ticket));
        }
    }
}
