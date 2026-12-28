<?php

namespace Tests\Feature\Admin\Billing;

use App\Events\Core\Invoice\InvoiceCancelled;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceServiceLineTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    private Invoice $draft;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $customer = Customer::factory()->create();
        $this->service = $this->createServiceModel($customer->id)->refresh();
        $this->draft = InvoiceService::createFreshInvoice($customer->id, 'USD', 'Draft');
    }

    public function test_a_service_added_to_a_draft_cancels_its_previous_unpaid_invoice(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $this->addServiceTo($this->draft)->assertSessionHas('success');

        $this->assertSame(Invoice::STATUS_CANCELLED, $previous->fresh()->status);
        $this->assertServiceHeldBy($this->draft);
        $this->assertSame(Invoice::STATUS_DRAFT, $this->draft->fresh()->status);
    }

    public function test_a_service_whose_invoice_is_partly_paid_is_refused_with_a_message(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        Setting::updateSettings(['store_currency' => 'USD']);
        $this->service->customer->addFund(100, 'Test');
        $this->assertTrue($previous->fresh()->addBalance(1));
        Event::fake([InvoiceCancelled::class]);

        $this->addServiceTo($this->draft)->assertSessionHas('error', __('admin.invoices.draft.partly_paid', ['id' => $previous->id]));

        Event::assertNotDispatched(InvoiceCancelled::class);
        $this->assertSame([Invoice::STATUS_PENDING, 1.0], [$previous->fresh()->status, (float) $previous->fresh()->balance]);
        $this->assertNull($previous->items()->firstOrFail()->cancelled_at);
        $this->assertServiceHeldBy($previous);
        $this->assertSame(0, $this->draft->items()->count());
    }

    public function test_a_service_added_to_a_draft_keeps_its_paid_invoice(): void
    {
        $paid = Invoice::factory()->create(['customer_id' => $this->service->customer_id, 'status' => Invoice::STATUS_PAID]);
        $this->service->update(['invoice_id' => $paid->id]);
        ServiceRenewals::create(['service_id' => $this->service->id, 'invoice_id' => $paid->id, 'start_date' => now(), 'end_date' => now()->addMonth(), 'period' => 1, 'first_period' => true]);

        $this->addServiceTo($this->draft)->assertSessionHas('success');

        $this->assertSame(Invoice::STATUS_PAID, $paid->fresh()->status);
        $this->assertServiceHeldBy($this->draft);
        $this->assertSame(ServiceRenewals::STATUS_PAID, ServiceRenewals::where('invoice_id', $paid->id)->firstOrFail()->status);
    }

    public function test_a_service_already_on_another_draft_is_refused_with_a_message(): void
    {
        $other = InvoiceService::createFreshInvoice($this->service->customer_id, 'USD', 'Other draft');
        $other->addService($this->service);

        $this->addServiceTo($this->draft)->assertSessionHas('error', $this->pendingMessage($other));

        $this->assertServiceHeldBy($other);
        $this->assertSame(0, $this->draft->items()->count());
    }

    public function test_a_service_added_twice_to_the_same_draft_is_refused_with_a_message(): void
    {
        $this->draft->addService($this->service);

        $this->addServiceTo($this->draft)->assertSessionHas('error', $this->pendingMessage($this->draft));

        $this->assertServiceHeldBy($this->draft);
    }

    public function test_a_service_with_a_paid_renewal_not_delivered_yet_is_refused_with_a_message(): void
    {
        $paid = ServiceService::createRenewalInvoice($this->service, 'monthly');
        Invoice::whereKey($paid->id)->update(['status' => Invoice::STATUS_PAID]);

        $this->addServiceTo($this->draft)->assertSessionHas('error', $this->pendingMessage($paid));

        $this->assertServiceHeldBy($paid);
        $this->assertSame(0, $this->draft->items()->count());
    }

    public function test_a_service_whose_line_was_removed_from_a_draft_can_be_added_again(): void
    {
        $this->draft->addService($this->service);
        $this->draft->items()->firstOrFail()->delete();

        $this->addServiceTo($this->draft)->assertSessionHas('success');

        $this->assertServiceHeldBy($this->draft);
    }

    public function test_a_service_that_cannot_be_added_keeps_its_previous_invoice(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        InvoiceItem::creating(fn () => throw new \RuntimeException('line refused'));

        try {
            $this->draft->addService($this->service->fresh());
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('line refused', $e->getMessage());
        }

        $this->assertSame(Invoice::STATUS_PENDING, $previous->fresh()->status);
        $this->assertServiceHeldBy($previous);
    }

    public function test_an_issued_invoice_takes_no_service_and_the_previous_invoice_stays_open(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->draft->forceFill(['issued_at' => now()])->saveQuietly();
        Event::fake([InvoiceCancelled::class]);

        try {
            $this->draft->addService($this->service->fresh());
            $this->fail('an issued invoice takes no new line');
        } catch (\LogicException) {
            Event::assertNotDispatched(InvoiceCancelled::class);
        }

        $this->assertServiceHeldBy($previous);
    }

    public function test_adding_a_service_requires_the_permission_to_manage_invoices(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $this->addServiceTo($this->draft, ['admin.show_invoices'])->assertForbidden();

        $this->assertServiceHeldBy($previous);
    }

    public function test_the_service_of_another_customer_is_refused_and_nothing_changes(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $foreign = InvoiceService::createFreshInvoice(Customer::factory()->create()->id, 'USD', 'Draft');
        Event::fake([InvoiceCancelled::class]);

        $this->addServiceTo($foreign)->assertSessionHas('error', __('admin.invoices.draft.other_customer'));

        Event::assertNotDispatched(InvoiceCancelled::class);
        $this->assertSame(Invoice::STATUS_PENDING, $previous->fresh()->status);
        $this->assertServiceHeldBy($previous);
        $this->assertSame(0, $foreign->items()->count());
    }

    #[DataProvider('closedStatuses')]
    public function test_a_closed_invoice_takes_no_service(string $status): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        Invoice::whereKey($this->draft->id)->update(['status' => $status]);

        $this->addServiceTo($this->draft)->assertSessionHas('error', __('admin.invoices.draft.closed'));

        $this->assertServiceHeldBy($previous);
        $this->assertSame(0, $this->draft->items()->count());
    }

    public static function closedStatuses(): array
    {
        return ['paid' => [Invoice::STATUS_PAID], 'cancelled' => [Invoice::STATUS_CANCELLED], 'refunded' => [Invoice::STATUS_REFUNDED]];
    }

    public function test_a_renewal_is_added_only_to_an_invoice_of_the_customer(): void
    {
        $foreign = $this->pendingInvoiceOf(Customer::factory()->create()->id);
        $own = $this->pendingInvoiceOf($this->service->customer_id);

        $this->renewOn($foreign->id)->assertSessionHas('error', __('admin.invoices.draft.other_customer'));
        $this->assertNull($this->service->fresh()->invoice_id);
        $this->assertSame(0, $foreign->items()->count());

        $this->renewOn($own->id)->assertSessionMissing('error');
        $this->assertServiceHeldBy($own);
    }

    public function test_a_renewal_on_an_unknown_invoice_leaves_the_waiting_renewal_in_place(): void
    {
        $previous = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->service->fresh()->update(['invoice_id' => null]);
        Event::fake([InvoiceCancelled::class]);

        $this->renewOn(999999, 'quarterly')->assertSessionHas('error', __('provisioning.admin.services.invoice_not_found'));

        Event::assertNotDispatched(InvoiceCancelled::class);
        $this->assertSame(Invoice::STATUS_PENDING, $previous->fresh()->status);
    }

    private function pendingInvoiceOf(int $customer): Invoice
    {
        $invoice = InvoiceService::createFreshInvoice($customer, 'USD', 'Waiting');
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PENDING]);

        return $invoice->fresh();
    }

    private function renewOn(int $invoice, string $billing = 'monthly'): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.renew', $this->service), ['invoice_id' => $invoice, 'billing' => $billing], ['admin.create_invoices', 'admin.manage_services', 'admin.show_services']);
    }

    private function addServiceTo(Invoice $invoice, array $permissions = ['admin.manage_invoices']): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.invoices.draft', ['invoice' => $invoice]), [
            'name' => 'Renewal', 'unit_price_ht' => 10, 'unit_setup_ht' => 0, 'quantity' => 1,
            'unit_price_ttc' => 12, 'unit_setup_ttc' => 0,
            'related' => 'service', 'related_id' => $this->service->id,
        ], $permissions);
    }

    private function pendingMessage(Invoice $invoice): string
    {
        return __('admin.invoices.draft.renewal_pending', ['id' => $invoice->id]);
    }

    private function assertServiceHeldBy(Invoice $invoice): void
    {
        $this->assertSame($invoice->id, (int) $this->service->fresh()->invoice_id);
        $this->assertSame([$invoice->id], ServiceRenewals::where('service_id', $this->service->id)->where('status', ServiceRenewals::STATUS_PENDING)->pluck('invoice_id')->all());
        $this->assertSame(1, $invoice->items()->where('type', 'renewal')->where('related_id', $this->service->id)->count());
    }
}
