<?php

namespace Tests\Feature;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportTicket;
use Database\Seeders\SupportDepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordAddressTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->createCustomerModel();
    }

    public function test_staff_get_not_found_at_the_address_of_an_invoice_that_no_longer_exists(): void
    {
        $invoice = $this->invoice();

        $this->performAdminAction('DELETE', route('admin.invoices.destroy', ['invoice' => $this->unknownAddress($invoice->id)]))->assertNotFound();

        $this->assertNotSoftDeleted($invoice);
    }

    public function test_a_customer_gets_not_found_at_the_address_of_an_invoice_that_no_longer_exists(): void
    {
        $invoice = $this->invoice();

        $this->actingAs($this->customer)->get(route('front.invoices.show', ['invoice' => $this->unknownAddress($invoice->id)]))->assertNotFound();
    }

    public function test_an_invoice_is_found_by_its_uuid_and_by_its_number(): void
    {
        foreach (['uuid', 'id'] as $key) {
            $invoice = $this->invoice();

            $response = $this->actingAs($this->customer)->get(route('front.invoices.show', ['invoice' => $invoice->$key]));
            while (ob_get_level() > 1) {
                ob_end_clean();
            }
            $response->assertOk();

            $this->performAdminAction('DELETE', route('admin.invoices.destroy', ['invoice' => $invoice->$key]))->assertRedirect();

            $this->assertSoftDeleted($invoice);
        }
    }

    public function test_staff_get_not_found_at_the_address_of_a_service_that_no_longer_exists(): void
    {
        $service = $this->createServiceModel($this->customer->id);

        $this->performAdminAction('DELETE', route('admin.services.destroy', ['service' => $this->unknownAddress($service->id)]))->assertNotFound();

        $this->assertNotSoftDeleted($service);
        $this->assertSame('active', $service->fresh()->status);
    }

    public function test_a_customer_gets_not_found_at_the_address_of_a_service_that_no_longer_exists(): void
    {
        $service = $this->createServiceModel($this->customer->id);

        $this->actingAs($this->customer)->post(route('front.services.name', ['service' => $this->unknownAddress($service->id)]), ['name' => 'Renamed'])->assertNotFound();

        $this->assertSame('Test Service', $service->fresh()->name);
    }

    public function test_a_service_is_found_by_its_uuid_and_by_its_number(): void
    {
        foreach (['uuid', 'id'] as $key) {
            $service = $this->createServiceModel($this->customer->id);

            $this->actingAs($this->customer)->post(route('front.services.name', ['service' => $service->$key]), ['name' => 'Renamed'])->assertRedirect();
            $this->assertSame('Renamed', $service->fresh()->name);

            $this->performAdminAction('DELETE', route('admin.services.destroy', ['service' => $service->$key]))->assertRedirect();
            $this->assertSoftDeleted($service);
        }
    }

    public function test_staff_get_not_found_at_the_address_of_a_ticket_that_no_longer_exists(): void
    {
        $ticket = $this->ticket();

        $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.close', ['ticket' => $this->unknownAddress($ticket->id)]))->assertNotFound();

        $this->assertSame('open', $ticket->fresh()->status);
    }

    public function test_a_customer_gets_not_found_at_the_address_of_a_ticket_that_no_longer_exists(): void
    {
        $ticket = $this->ticket();

        $this->actingAs($this->customer)->delete(route('front.support.close', ['ticket' => $this->unknownAddress($ticket->id)]))->assertNotFound();

        $this->assertSame('open', $ticket->fresh()->status);
    }

    public function test_a_ticket_is_found_by_its_uuid_and_by_its_number(): void
    {
        foreach (['uuid', 'id'] as $key) {
            $closedByCustomer = $this->ticket();
            $this->actingAs($this->customer)->delete(route('front.support.close', ['ticket' => $closedByCustomer->$key]))->assertRedirect();
            $this->assertSame('closed', $closedByCustomer->fresh()->status);

            $closedByStaff = $this->ticket();
            $this->performAdminAction('DELETE', route('admin.helpdesk.tickets.close', ['ticket' => $closedByStaff->$key]))->assertRedirect();
            $this->assertSame('closed', $closedByStaff->fresh()->status);
        }
    }

    // A well-formed uuid that belongs to no record and starts with the given number.
    private function unknownAddress(int $number): string
    {
        return substr($number.'abcdefab', 0, 8).'-1234-4abc-8def-1234567890ab';
    }

    private function invoice(): Invoice
    {
        return Invoice::factory()->create(['customer_id' => $this->customer->id]);
    }

    private function ticket(): SupportTicket
    {
        $this->seed(SupportDepartmentSeeder::class);

        return SupportTicket::factory()->create(['customer_id' => $this->customer->id]);
    }
}
