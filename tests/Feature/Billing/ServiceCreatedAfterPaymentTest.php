<?php

namespace Tests\Feature\Billing;

use App\Mail\Invoice\InvoicePaidEmail;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Coupon;
use App\Models\Store\CouponUsage;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A payment stays settled when one of the services it buys has to be created later. */
class ServiceCreatedAfterPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Service $renewed;

    private Coupon $coupon;

    private Invoice $invoice;

    private InvoiceItem $waiting;

    private InvoiceItem $next;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        Exceptions::fake();
        $this->travelTo('2027-03-10 12:00:00');
        $this->renewed = $this->createServiceModel($this->createCustomerModel()->id);
        $this->coupon = Coupon::create(['code' => 'WELCOME', 'type' => 'fixed', 'applied_month' => 1, 'free_setup' => false, 'first_order_only' => false, 'max_uses' => 0, 'max_uses_per_customer' => 0, 'usages' => 0]);
        $this->invoice = Invoice::factory()->create(['customer_id' => $this->renewed->customer_id, 'status' => Invoice::STATUS_DRAFT, 'currency' => 'USD']);
        $product = $this->createProductModel('active', 10);
        $line = ['invoice_id' => $this->invoice->id, 'type' => 'service', 'related_id' => $product->id, 'data' => ['billing' => 'monthly']];
        $discount = ['id' => $this->coupon->id, 'code' => 'WELCOME', 'type' => 'fixed', 'value_price' => 5, 'value_setup' => 0, 'sub_price' => 5, 'sub_setup' => 0];
        $this->waiting = InvoiceItem::factory()->create($line + ['quantity' => 3]);
        $this->next = InvoiceItem::factory()->create($line + ['quantity' => 1, 'discount' => $discount]);
        ServiceService::createRenewalInvoice($this->renewed, 'monthly', InvoiceService::APPEND_SERVICE, $this->invoice->id);
        Invoice::whereKey($this->invoice->id)->update(['status' => Invoice::STATUS_PENDING]);
    }

    #[DataProvider('deliveries')]
    public function test_a_payment_goes_on_when_one_of_its_services_has_to_be_created_later(\Throwable $failure, bool $byTheTeam): void
    {
        $this->failOnSecondService($failure);

        $paid = rescue(fn () => $this->invoice->fresh()->complete(), fn (\Throwable $e) => $e->getMessage(), false);

        $this->assertSame([], $this->servicesOf($this->waiting), 'all the services of a line are created, or none');
        $this->assertSame(1, (int) $this->renewed->fresh()->renewals, 'the renewal of the same invoice is delivered');
        Notification::assertSentToTimes($this->renewed->customer, InvoicePaidEmail::class, 1);
        $this->assertSame([1, 1], [(int) $this->coupon->fresh()->usages, CouponUsage::count()], 'the use of the coupon is counted');
        $this->assertCount(1, $this->servicesOf($this->next), 'the services of the next line are created');
        $this->assertTrue($paid, 'the payment is accepted');
        Exceptions::assertReported($failure::class);
        Exceptions::assertReportedCount(1);

        if ($byTheTeam) {
            $this->performAdminAction('POST', route('admin.invoices.deliver', ['invoice' => $this->invoice, 'invoiceItem' => $this->waiting]))
                ->assertSessionHas('success', __('admin.invoices.deliveredsuccess'));
        }
        $this->travel(3)->minutes();
        $this->artisan('invoices:delivery');
        $this->artisan('invoices:delivery');

        $services = $this->servicesOf($this->waiting);
        $this->assertCount(3, $services);
        $this->assertSame(5, Service::count(), 'no service is left behind');
        $this->assertSame([Service::STATUS_ACTIVE], Service::pluck('status')->unique()->all());
        $this->assertSame(3, ServiceRenewals::whereIn('service_id', $services)->where('first_period', true)->count());
        $this->assertNotNull($this->waiting->fresh()->delivered_at);
        $this->assertSame([1, 1], [(int) $this->renewed->fresh()->renewals, (int) $this->coupon->fresh()->usages]);
        Notification::assertSentToTimes($this->renewed->customer, InvoicePaidEmail::class, 1);
    }

    public static function deliveries(): array
    {
        return [
            'exception, then the scheduled task' => [new \RuntimeException('The table is full'), false],
            'error, then the team' => [new \TypeError('product type error'), true],
        ];
    }

    private function servicesOf(InvoiceItem $line): array
    {
        return array_filter(explode(',', (string) $line->fresh()->getMetadata('services')));
    }

    private function failOnSecondService(\Throwable $failure): void
    {
        $created = 0;
        DB::connection()->beforeExecuting(function (string $query) use (&$created, $failure) {
            if (str_starts_with($query, 'insert into `services`') && ++$created === 2) {
                throw $failure;
            }
        });
    }
}
