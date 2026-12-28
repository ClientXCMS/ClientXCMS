<?php

namespace Tests\Feature\Helpdesk;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TicketRelatedItemsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->customer = $this->createCustomerModel();
    }

    public function test_an_invoice_and_a_service_with_the_same_number_are_both_offered(): void
    {
        $service = $this->createServiceModel($this->customer->id);
        $invoice = $this->invoice(Invoice::STATUS_PENDING, ['id' => $service->id]);

        $this->assertSame(["invoice-{$invoice->id}", "service-{$service->id}", 'none'], $this->offered());
    }

    public function test_a_draft_invoice_is_not_offered(): void
    {
        $this->invoice(Invoice::STATUS_DRAFT);
        $paid = $this->invoice(Invoice::STATUS_PAID);

        $this->assertSame(["invoice-{$paid->id}", 'none'], $this->offered());
    }

    public function test_a_ticket_is_linked_to_an_issued_invoice_and_not_to_a_draft(): void
    {
        $draft = $this->invoice(Invoice::STATUS_DRAFT);
        $pending = $this->invoice(Invoice::STATUS_PENDING);

        $this->open($draft)->assertSessionHasErrors('related_id');
        $this->assertSame(0, SupportTicket::count());

        $this->open($pending)->assertSessionHasNoErrors();
        $this->assertSame("invoice-{$pending->id}", SupportTicket::sole()->relatedValue());
    }

    public function test_the_page_of_the_staff_keeps_the_item_of_the_ticket_selected(): void
    {
        $draft = $this->invoice(Invoice::STATUS_DRAFT);
        $this->invoice(Invoice::STATUS_PAID);
        $ticket = SupportTicket::factory()->create([
            'department_id' => SupportDepartment::factory()->create()->id, 'customer_id' => $this->customer->id, 'related_type' => 'invoice', 'related_id' => $draft->id,
        ]);

        $page = $this->performAdminAction('GET', route('admin.helpdesk.tickets.show', $ticket))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="invoice-'.$draft->id.'"\s+selected/', $page);
    }

    private function invoice(string $status, array $data = []): Invoice
    {
        return Invoice::factory()->create($data + ['customer_id' => $this->customer->id, 'status' => $status]);
    }

    private function open(Invoice $invoice): TestResponse
    {
        return $this->actingAs($this->customer)->post(route('front.support.create'), [
            'department_id' => SupportDepartment::factory()->create()->id, 'priority' => 'low', 'subject' => 'Invoice', 'content' => 'A question', 'related_id' => 'invoice-'.$invoice->id,
        ]);
    }

    /** @return list<string> */
    private function offered(): array
    {
        Sanctum::actingAs($this->customer, ['client-api']);

        return array_keys($this->getJson('/api/client/tickets/departments')->assertOk()->json('related_items'));
    }
}
