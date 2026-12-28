<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The renewal of a service that staff add to an invoice takes the place of the one that waits for a payment. */
class ServiceAddedToDraftTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $service;

    private Invoice $draft;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'proforma']);
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->service = $this->createServiceModel($this->customer->id, prices: ['monthly' => 10])->refresh();
        $this->draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'Draft');
    }

    public function test_the_previous_unpaid_invoice_closes_and_the_draft_bills_the_period(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $this->addService()->assertSessionHas('success');

        $this->assertSame(Invoice::STATUS_CANCELLED, $previous->fresh()->status);
        $this->assertDraftHoldsTheService();
    }

    public function test_a_previous_paid_invoice_stays_paid_and_the_draft_open(): void
    {
        $paid = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_PAID]);
        $this->service->update(['invoice_id' => $paid->id]);

        $this->addService()->assertSessionHas('success');

        $this->assertSame(Invoice::STATUS_PAID, $paid->fresh()->status);
        $this->assertDraftHoldsTheService();
    }

    public function test_the_previous_invoice_stays_open_when_the_service_cannot_be_added(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        InvoiceItem::creating(fn () => throw new \RuntimeException('line refused'));

        $this->assertThrows(fn () => $this->draft->addService($this->service->fresh()), \RuntimeException::class, 'line refused');

        $this->assertSame(Invoice::STATUS_PENDING, $previous->fresh()->status);
        $this->assertSame($previous->id, $this->service->fresh()->invoice_id);
        $this->assertSame(1, ServiceRenewals::where('invoice_id', $previous->id)->where('status', ServiceRenewals::STATUS_PENDING)->count());
    }

    public function test_a_previous_invoice_that_bills_another_service_stays_open(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $other = $this->createServiceModel($this->customer->id, prices: ['monthly' => 10])->refresh();
        $previous->addService($other);

        rescue(fn () => $this->draft->addService($this->service->fresh()), report: false);

        $this->assertSame([Invoice::STATUS_PENDING, 2], [$previous->fresh()->status, $previous->items()->whereNull('cancelled_at')->count()]);
        $this->assertSame($previous->id, $other->fresh()->invoice_id);
        $this->assertSame(Invoice::STATUS_DRAFT, $this->draft->fresh()->status);
    }

    public function test_what_the_customer_paid_on_the_previous_invoice_comes_back(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly')->fresh();
        $this->assertTrue($previous->addBalance(4));

        $this->addService()->assertSessionHas('success');

        $this->assertSame([Invoice::STATUS_CANCELLED, 0.0], [$previous->fresh()->status, (float) $previous->fresh()->balance]);
        $this->assertEqualsWithDelta(100, (float) $this->customer->fresh()->balance, 0.001);
        $this->assertDraftHoldsTheService();
    }

    /** Staff note there a payment made elsewhere, a quote the discount that was agreed. */
    public function test_a_previous_invoice_partly_settled_another_way_stays_open(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        Invoice::whereKey($previous->id)->update(['balance' => 2]);

        rescue(fn () => $this->draft->addService($this->service->fresh()), report: false);

        $this->assertSame([Invoice::STATUS_PENDING, 2.0], [$previous->fresh()->status, (float) $previous->fresh()->balance]);
        $this->assertSame(Invoice::STATUS_DRAFT, $this->draft->fresh()->status);
    }

    public function test_a_renewal_invoiced_after_the_service_was_read_closes_too(): void
    {
        $readBefore = $this->service->fresh();
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $this->draft->addService($readBefore);

        $this->assertSame(Invoice::STATUS_CANCELLED, $previous->fresh()->status);
        $this->assertSame($this->draft->id, $this->service->fresh()->invoice_id);
    }

    public function test_an_invoice_that_already_bills_the_service_stays_open_when_it_is_added_again(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');

        rescue(fn () => $invoice->addService($this->service->fresh()), report: false);

        $this->assertSame([Invoice::STATUS_PENDING, 1], [$invoice->fresh()->status, $invoice->items()->count()]);
        $this->assertSame($invoice->id, $this->service->fresh()->invoice_id);
    }

    private function addService(): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.invoices.draft', $this->draft), [
            'name' => 'Renewal', 'unit_price_ht' => 10, 'unit_setup_ht' => 0, 'quantity' => 1,
            'unit_price_ttc' => 10, 'unit_setup_ttc' => 0,
            'related' => 'service', 'related_id' => $this->service->id,
        ]);
    }

    private function assertDraftHoldsTheService(): void
    {
        $draft = $this->draft->fresh();
        $this->assertSame([Invoice::STATUS_DRAFT, 10.0], [$draft->status, (float) $draft->total]);
        $this->assertNull($draft->items()->where('type', 'renewal')->where('related_id', $this->service->id)->sole()->cancelled_at);
        $this->assertSame($draft->id, $this->service->fresh()->invoice_id);
        $this->assertSame(1, ServiceRenewals::where('invoice_id', $draft->id)->where('status', ServiceRenewals::STATUS_PENDING)->count());
    }
}
