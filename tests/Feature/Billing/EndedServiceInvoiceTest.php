<?php

namespace Tests\Feature\Billing;

use App\Exceptions\ExternalApiException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

/** An ended service stays ended when an invoice written before its end is paid: staff decide what to do with the line. */
class EndedServiceInvoiceTest extends TestCase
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
        $small = $this->createProductModel('active', 10, ['monthly' => 5]);
        $this->big = $this->createProductModel('active', 10, ['monthly' => 50]);
        $this->big->update(['sort_order' => 2]);
        $this->customer = $this->createCustomerModel();
        $service = $this->createServiceModel($this->customer->id, 'active', []);
        $service->update(['product_id' => $small->id, 'billing' => 'monthly', 'expires_at' => now()->addDays(20)->startOfMinute()]);
        PricingService::forgot();
        $this->service = Service::find($service->id);
    }

    public static function ends(): array
    {
        return [
            'cancelled now' => [fn (Service $service) => $service->cancel('no longer needed', new \DateTime, true)],
            'expired' => [fn (Service $service) => $service->expire()],
            'cancelled by the scheduler' => [fn (Service $service) => $service->markAsCancelled()],
            'deleted by staff' => [fn (Service $service) => $service->delete()],
            'expired by staff while its server does not answer' => [function (Service $service) {
                $driver = \Mockery::mock(RecordingServerType::class)->makePartial();
                $driver->shouldReceive('expireAccount')->andThrow(new ExternalApiException('no answer'));
                app('extension')->addProductType(new RecordingProductType($driver));
                $service->update(['type' => RecordingServerType::UUID]);
                $service->expire(true);
            }],
        ];
    }

    #[DataProvider('ends')]
    public function test_a_line_paid_after_the_end_of_the_service_is_left_to_staff_and_noted_once(\Closure $end): void
    {
        [$renewal, $upgrade] = $this->unpaidInvoices();
        $this->travel(1)->minutes();
        $end($this->service->fresh());
        $ended = $this->stored();
        $this->assertNotSame(Service::STATUS_ACTIVE, $ended['status'].($ended['deleted_at'] ? ' deleted' : ''));

        $this->payLate($renewal, $upgrade);

        $this->assertSame($ended, $this->stored());
        foreach ([$renewal, $upgrade] as $invoice) {
            $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
            $this->assertNull($invoice->items()->sole()->delivered_at);
            $this->assertSame(1, $this->refusals($invoice));
        }
    }

    public function test_the_lines_are_delivered_once_staff_have_restored_the_service(): void
    {
        [$renewal, $upgrade] = $this->unpaidInvoices();
        $this->travel(1)->minutes();
        $this->service->fresh()->cancel('no longer needed', new \DateTime, true);
        $expiresAt = $this->service->fresh()->expires_at;
        $this->payLate($renewal, $upgrade);

        $this->service->fresh()->uncancel();
        $this->artisan('invoices:delivery')->run();

        $service = $this->service->fresh();
        $this->assertSame($this->big->id, $service->product_id);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->expires_at);
        $this->assertNotNull($renewal->items()->sole()->delivered_at);
    }

    public function test_a_renewal_asked_after_the_expiry_date_does_not_outlive_the_service(): void
    {
        $this->travel(22)->days();
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->travel(7)->days();
        $this->service->fresh()->expire();

        $this->payLate($renewal);

        $this->assertSame(Service::STATUS_EXPIRED, $this->service->fresh()->status);
        $this->assertSame(1, $this->refusals($renewal));
    }

    /** The payment of the invoice can be confirmed while its service ends. */
    public function test_an_invoice_paid_meanwhile_stays_paid_when_its_service_ends(): void
    {
        $readBefore = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->fresh();
        $readBefore->fresh()->complete();
        $stored = fn () => [
            DB::table('invoices')->where('id', $readBefore->id)->first(),
            DB::table('invoice_items')->where('invoice_id', $readBefore->id)->get()->all(),
            DB::table('invoice_logs')->where('invoice_id', $readBefore->id)->count(),
        ];
        $before = $stored();

        $readBefore->cancelUnlessPaid();

        $this->assertEquals($before, $stored());
        $this->assertSame(Invoice::STATUS_PAID, $readBefore->status);
    }

    public function test_staff_can_still_sell_a_renewal_of_an_ended_service(): void
    {
        $this->service->expire();
        $this->travel(1)->minutes();
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');

        $renewal->fresh()->complete();

        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        $this->assertSame(0, $this->refusals($renewal));
    }

    public function test_a_suspended_service_is_still_renewed_and_put_back_online(): void
    {
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->travel(21)->days();
        $this->service->fresh()->suspendForExpiry();

        $renewal->fresh()->complete();

        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        $this->assertSame(0, $this->refusals($renewal));
    }

    public function test_staff_are_told_when_an_ended_service_cannot_be_upgraded(): void
    {
        $this->service->cancel('no longer needed', new \DateTime, true);
        $productId = $this->service->fresh()->product_id;

        $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $this->service]), ['product_id' => $this->big->id, 'type' => 'no_invoice'])
            ->assertSessionHas('error', __('provisioning.admin.services.delivery.terminated', ['id' => $this->service->id]));

        $this->assertSame($productId, $this->service->fresh()->product_id);
    }

    /** A renewal being paid and an upgrade, none of them linked to the service any more. */
    private function unpaidInvoices(): array
    {
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'bank_transfert']);
        $upgrade = InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $this->big);
        $this->service->fresh()->update(['invoice_id' => null]);

        return [$renewal, $upgrade];
    }

    /** A bank transfer received late: staff mark the invoices as paid, then the delivery runs twice. */
    private function payLate(Invoice ...$invoices): void
    {
        foreach ($invoices as $invoice) {
            $invoice->fresh()->complete(false, allowClosed: true);
        }
        $this->travel(5)->minutes();
        $this->artisan('invoices:delivery')->run();
        $this->artisan('invoices:delivery')->run();
    }

    private function stored(): array
    {
        $service = Service::withTrashed()->find($this->service->id);

        return ['status' => $service->status, 'product_id' => $service->product_id, 'renewals' => $service->renewals, 'expires_at' => (string) $service->expires_at, 'deleted_at' => (string) $service->deleted_at];
    }

    private function refusals(Invoice $invoice): int
    {
        return InvoiceLog::where('invoice_id', $invoice->id)->where('status', 'delivery_refused')->count();
    }
}
