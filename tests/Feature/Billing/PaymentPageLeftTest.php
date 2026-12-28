<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** A customer who leaves the page of a payment provider gives up an invoice that waits for a payment, and nothing else. */
class PaymentPageLeftTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $service;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD']);
        $this->customer = $this->createCustomerModel();
        $this->service = $this->createServiceModel($this->customer->id)->refresh();
        $this->invoice = ServiceService::createRenewalInvoice($this->service, 'monthly')->fresh();
    }

    #[TestWith([Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_DRAFT])]
    public function test_an_invoice_that_waits_for_no_payment_stays_as_it_is(string $status): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => $status]);
        $before = $this->stored();
        $this->travel(1)->minutes();

        $response = $this->leave();

        $this->assertEquals($before, $this->stored());
        $response->assertRedirect(route('front.invoices.show', $this->invoice))->assertSessionMissing('warning');
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_FAILED])]
    public function test_an_invoice_still_to_pay_is_cancelled(string $status): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => $status]);

        $this->leave()->assertRedirect(route('front.invoices.show', $this->invoice))->assertSessionHas('warning', __('global.invoice_was_cancelled'));

        $this->assertSame(Invoice::STATUS_CANCELLED, $this->invoice->fresh()->status);
        $this->assertNull($this->service->fresh()->invoice_id);
    }

    /** The provider can confirm the payment while the customer is on the way back. */
    public function test_a_payment_confirmed_meanwhile_is_kept(): void
    {
        $readBefore = $this->invoice->fresh();
        $this->invoice->complete();
        $before = $this->stored();

        $readBefore->cancelUnlessPaid();

        $this->assertEquals($before, $this->stored());
        $this->assertSame(Invoice::STATUS_PAID, $readBefore->status);
    }

    private function leave(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->get(route('gateways.cancel', ['invoice' => $this->invoice->uuid, 'gateway' => 'none']));
    }

    private function stored(): array
    {
        return [
            DB::table('invoices')->where('id', $this->invoice->id)->first(),
            DB::table('invoice_items')->where('invoice_id', $this->invoice->id)->get()->all(),
            DB::table('services')->where('id', $this->service->id)->first(),
            DB::table('service_renewals')->where('service_id', $this->service->id)->get()->all(),
            DB::table('invoice_logs')->where('invoice_id', $this->invoice->id)->count(),
        ];
    }
}
