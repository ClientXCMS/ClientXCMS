<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An invoice created before the end of a service must not bring the service back: its account is gone from the
 * server, and its place there may belong to somebody else.
 */
class TerminatedServiceInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $big;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'add_setupfee_on_upgrade' => 'false']);
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        \App\Services\Store\GatewayService::forgotAvailable();
        $small = $this->createProductModel('active', 10, ['monthly' => 5]);
        $this->big = $this->createProductModel('active', 10, ['monthly' => 50]);
        $this->big->update(['sort_order' => 2]);
        $this->customer = Customer::factory()->create(['balance' => 1000]);
        $this->customer->markEmailAsVerified();
        $service = $this->createServiceModel($this->customer->id, 'active', []);
        $service->update(['product_id' => $small->id, 'billing' => 'monthly', 'expires_at' => now()->addDays(20)->startOfMinute()]);
        PricingService::forgot();
        $this->service = Service::find($service->id);
    }

    /** A renewal and an upgrade, none of them linked to the service any more. */
    private function unpaidInvoices(): array
    {
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $upgrade = InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $this->big);
        $this->service->fresh()->update(['invoice_id' => null]);

        return [$renewal, $upgrade];
    }

    private function payWithBalance(Invoice $invoice): void
    {
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']));
        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'balance']));
    }

    private function deliverLater(): void
    {
        $this->travel(5)->minutes();
        $this->artisan('invoices:delivery')->run();
        $this->artisan('invoices:delivery')->run();
    }

    public static function terminations(): array
    {
        return [
            'cancelled now' => [fn (Service $service) => $service->cancel('no longer needed', new \DateTime, true)],
            'expired' => [fn (Service $service) => $service->expire()],
            'marked as cancelled by the scheduler' => [fn (Service $service) => $service->markAsCancelled()],
            'deleted by staff' => [fn (Service $service) => $service->delete()],
        ];
    }

    #[DataProvider('terminations')]
    public function test_the_unpaid_invoices_of_a_service_are_cancelled_with_it(\Closure $terminate): void
    {
        $invoices = $this->unpaidInvoices();

        $terminate($this->service->fresh());

        $status = Service::withTrashed()->find($this->service->id)->status;
        foreach ($invoices as $invoice) {
            $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
            $this->payWithBalance($invoice);
        }
        $this->deliverLater();
        $this->assertSame($status, Service::withTrashed()->find($this->service->id)->status);
        $this->assertEqualsWithDelta(1000, (float) $this->customer->fresh()->balance, 0.001);
    }

    #[DataProvider('terminations')]
    public function test_an_invoice_left_open_by_an_earlier_version_is_refused_before_payment(\Closure $terminate): void
    {
        $invoices = $this->unpaidInvoices();
        $this->travel(1)->minutes();
        $terminate($this->service->fresh());
        Invoice::whereIn('id', collect($invoices)->pluck('id'))->update(['status' => Invoice::STATUS_PENDING]);

        foreach ($invoices as $invoice) {
            $this->payWithBalance($invoice);
            $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
            $this->assertFalse(Invoice::find($invoice->id)->complete());
        }
        $this->assertEqualsWithDelta(1000, (float) $this->customer->fresh()->balance, 0.001);
    }

    public function test_a_line_paid_after_the_end_of_the_service_is_not_delivered_and_staff_are_told_once(): void
    {
        [$renewal, $upgrade] = $this->unpaidInvoices();
        $this->travel(1)->minutes();
        $this->service->fresh()->cancel('abuse', new \DateTime, true);
        $expiresAt = $this->service->fresh()->expires_at;

        // A bank transfer received late: staff mark the cancelled invoices as paid.
        $renewal->fresh()->complete(false, allowClosed: true);
        $upgrade->fresh()->complete(false, allowClosed: true);
        $this->deliverLater();

        $service = $this->service->fresh();
        $this->assertSame(Service::STATUS_CANCELLED, $service->status);
        $this->assertEquals($expiresAt, $service->expires_at);
        $this->assertNotSame($this->big->id, $service->product_id);
        foreach ([$renewal, $upgrade] as $invoice) {
            $this->assertNull($invoice->items()->first()->delivered_at);
            $this->assertSame(1, InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::DELIVERY_REFUSED)->count());
        }

        // Once staff have restored the service, both lines can be delivered.
        $service->uncancel();
        $this->artisan('invoices:delivery')->run();
        $service = $this->service->fresh();
        $this->assertSame($this->big->id, $service->product_id);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->expires_at);
    }

    public function test_a_renewal_asked_after_the_expiry_date_does_not_outlive_the_service(): void
    {
        $this->travel(22)->days();
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->travel(7)->days();
        $this->service->fresh()->expire();
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);

        // The bank transfer arrives late.
        $renewal->fresh()->complete(false, allowClosed: true);

        $this->assertSame(Service::STATUS_EXPIRED, $this->service->fresh()->status);
        $this->assertSame(1, InvoiceLog::where('invoice_id', $renewal->id)->where('status', InvoiceLog::DELIVERY_REFUSED)->count());
    }

    public function test_a_cancellation_at_the_end_of_the_period_leaves_the_upgrade_payable(): void
    {
        [$renewal, $upgrade] = $this->unpaidInvoices();

        $this->service->fresh()->cancel('moving', $this->service->fresh()->expires_at, false);

        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->assertTrue($upgrade->fresh()->canPay());
    }

    /** @return array{Service, Invoice} another service of the customer, and the invoice that renews both */
    private function sharedInvoice(string $billingMode): array
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $other = $this->createServiceModel($this->customer->id, 'active', []);
        $other->update(['product_id' => $this->service->product_id, 'billing' => 'monthly', 'expires_at' => now()->addDays(5), 'invoice_id' => null]);
        $shared = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');
        foreach ([$this->service, $other] as $service) {
            InvoiceService::appendServiceOnExistingInvoice($service->fresh(), $shared);
            $service->fresh()->update(['invoice_id' => $shared->id]);
        }
        $shared = Invoice::find($shared->id);
        $shared->update(['status' => Invoice::STATUS_PENDING]);

        return [$other, $shared];
    }

    public function test_a_proforma_stays_payable_for_its_other_services_when_one_of_them_ends(): void
    {
        [$other, $shared] = $this->sharedInvoice('proforma');

        $this->service->fresh()->cancel('moving', now()->addDays(3), false);
        $this->assertSame([$other->id], $shared->fresh()->items->pluck('related_id')->all());
        $this->assertEqualsWithDelta(5, (float) $shared->fresh()->total, 0.001);
        $this->travel(4)->days();
        $this->service->fresh()->markAsCancelled();
        $this->artisan('services:renewals')->run();

        $this->assertTrue($shared->fresh()->canPay());
        $this->assertSame($shared->id, $other->fresh()->invoice_id, 'the other service is not invoiced twice');
    }

    public function test_the_other_services_of_an_invoice_with_its_final_number_are_invoiced_on_their_own(): void
    {
        [$other, $shared] = $this->sharedInvoice('invoice');

        $this->service->fresh()->cancel('moving', now()->addDays(3), false);
        $this->artisan('services:renewals')->run();

        $this->assertSame(Invoice::STATUS_CANCELLED, $shared->fresh()->status);
        $this->assertNotContains($other->fresh()->invoice_id, [null, $shared->id]);
    }

    public function test_staff_can_still_sell_a_renewal_of_an_ended_service(): void
    {
        $this->service->expire();
        $this->travel(1)->minutes();
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');

        $this->payWithBalance($renewal);

        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
    }

    public function test_staff_are_told_when_an_ended_service_cannot_be_upgraded(): void
    {
        $this->service->cancel('abuse', new \DateTime, true);
        $productId = $this->service->fresh()->product_id;

        $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $this->service]), ['product_id' => $this->big->id, 'type' => 'no_invoice'])
            ->assertSessionHas('error');

        $this->assertSame($productId, $this->service->fresh()->product_id);
    }

    public function test_the_upgrade_line_is_kept_payable_while_the_service_is_active(): void
    {
        [, $upgrade] = $this->unpaidInvoices();

        $this->payWithBalance($upgrade);
        $this->deliverLater();

        $this->assertSame($this->big->id, $this->service->fresh()->product_id);
    }
}
