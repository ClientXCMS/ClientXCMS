<?php

namespace Tests\Feature\Services;

use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CancelledDeliveryInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
    }

    public function test_a_paid_invoice_stays_paid_and_the_staff_is_told_when_the_delivery_is_cancelled(): void
    {
        [$service, $invoice] = $this->paidOrder();

        $response = $this->cancelDelivery($service);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $response->assertSessionHas('success', __('provisioning.admin.services.cancel.success'))
            ->assertSessionHas('warning', __('provisioning.admin.services.cancel.paid_invoice', ['number' => $invoice->invoice_number]));
    }

    public function test_a_service_whose_delivery_is_cancelled_is_not_delivered_by_the_next_scheduled_run(): void
    {
        [$service, $invoice] = $this->paidOrder();

        $this->cancelDelivery($service);
        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->assertNull($invoice->items()->sole()->delivered_at);
        $this->assertSame(1, Service::count());
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_DRAFT])]
    public function test_an_unpaid_invoice_is_closed_when_the_delivery_is_cancelled(string $status): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, Service::STATUS_PENDING);
        $service->update(['billing' => 'monthly']);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        Invoice::whereKey($invoice->id)->update(['status' => $status]);
        // Like an order: only the first period of the service knows its invoice.
        $service->update(['invoice_id' => null]);

        $this->cancelDelivery($service)->assertSessionHas('success')->assertSessionMissing('warning');

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
    }

    public function test_an_order_that_waits_for_its_payment_again_is_closed_when_the_delivery_is_cancelled(): void
    {
        [$service, $invoice] = $this->paidOrder();
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PENDING]);

        $this->cancelDelivery($service)->assertSessionHas('success')->assertSessionMissing('warning');

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
    }

    private function paidOrder(): array
    {
        $invoice = InvoiceService::createInvoiceFromProduct($this->createCustomerModel(), $this->createProductModel(), 'monthly', 'USD');
        $invoice->complete();
        $service = Service::sole();
        $this->assertSame([Invoice::STATUS_PAID, Service::STATUS_PENDING], [$invoice->fresh()->status, $service->status]);

        return [$service, $invoice->fresh()];
    }

    private function cancelDelivery(Service $service): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'cancel_delivery']), [], ['admin.manage_services']);
    }
}
