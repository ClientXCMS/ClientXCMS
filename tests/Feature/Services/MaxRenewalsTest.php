<?php

namespace Tests\Feature\Services;

use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MaxRenewalsTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->startOfSecond());
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['days_before_creation_renewal_invoice' => 7], null, false);
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)]);
    }

    public static function counts(): array
    {
        return [
            'no maximum' => [12, null, true],
            'one renewal left' => [1, 2, true],
            'last renewal made' => [2, 2, false],
            'maximum lowered since' => [3, 2, false],
        ];
    }

    #[DataProvider('counts')]
    public function test_a_service_is_invoiced_until_its_last_renewal(int $renewals, ?int $max, bool $invoiced): void
    {
        $this->service->forceFill(['renewals' => $renewals, 'max_renewals' => $max])->saveQuietly();

        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertSame($invoiced, $this->service->fresh()->canRenew());
        $this->assertSame($invoiced, $this->service->fresh()->invoice_id !== null);
        $this->assertSame($invoiced ? 1 : 0, Invoice::count());
    }

    #[DataProvider('counts')]
    public function test_a_subscription_is_collected_until_the_last_renewal(int $renewals, ?int $max, bool $collected): void
    {
        ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        Subscription::create(['customer_id' => $this->service->customer_id, 'service_id' => $this->service->id, 'state' => 'active', 'payment_method_id' => 'card', 'billing_day' => DB::scalar('select day(curdate())')]);
        $this->service->fresh()->forceFill(['renewals' => $renewals, 'max_renewals' => $max])->saveQuietly();

        $this->assertSame($collected ? [$this->service->id] : [], Service::getSubscriptionCanBeRenew()->pluck('id')->all());
    }

    public function test_the_last_renewal_paid_is_the_last_one_invoiced(): void
    {
        $this->service->forceFill(['renewals' => 0, 'max_renewals' => 1])->saveQuietly();
        $this->artisan('services:renewals')->assertSuccessful();
        Invoice::sole()->complete();
        $this->artisan('invoices:delivery')->assertSuccessful();
        $renewed = $this->service->fresh();
        $this->assertSame([1, null], [$renewed->renewals, $renewed->invoice_id]);

        $this->travelTo($renewed->expires_at->copy()->subDays(3));
        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertSame(1, Invoice::count());
    }

    /** The maximum of a product is a free text: only a number above zero limits the services ordered. */
    #[TestWith(['3', 3])]
    #[TestWith(['0', null])]
    #[TestWith([null, null])]
    #[TestWith(['', null])]
    #[TestWith(['unlimited', null])]
    public function test_an_ordered_service_takes_the_maximum_written_on_its_product(?string $written, ?int $max): void
    {
        $product = $this->createProductModel('active', 5);
        $product->attachMetadata('max_renewals', $written);
        $customer = $this->service->customer;
        $invoice = InvoiceService::createFreshInvoice($customer->id, 'USD', 'Order');
        $item = $invoice->items()->create([
            'name' => 'Order', 'description' => 'Order', 'quantity' => 1, 'type' => 'service', 'related_id' => $product->id, 'data' => ['billing' => 'monthly'],
            'unit_price_ht' => 10, 'unit_price_ttc' => 10, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);

        [$service] = InvoiceService::createServicesFromInvoiceItem($invoice, $item);

        $this->assertSame($max, $service->fresh()->max_renewals);
    }

    #[TestWith(['0', null])]
    #[TestWith([0, null])]
    #[TestWith(['', null])]
    #[TestWith(['3', 3])]
    public function test_the_maximum_typed_by_staff_is_a_number_above_zero(int|string $typed, ?int $max): void
    {
        $this->service->forceFill(['max_renewals' => 5])->saveQuietly();
        $form = ['customer_id' => $this->service->customer_id, 'name' => 'Typed', 'type' => 'none', 'billing' => 'monthly', 'currency' => 'USD', 'expires_at' => now()->addMonth()->format('Y-m-d H:i:s'), 'max_renewals' => $typed, 'product_id' => 'none', 'server_id' => 'none', 'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]]];

        $this->performAdminAction('PUT', route('admin.services.update', $this->service), $form + ['status' => 'active'])->assertSessionHasNoErrors()->assertRedirect();
        $this->performAdminAction('POST', route('admin.services.store'), $form + ['create' => '1'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($max, $this->service->fresh()->max_renewals);
        $this->assertSame($max, Service::latest('id')->first()->max_renewals);

        $this->service->fresh()->forceFill(['max_renewals' => 5])->saveQuietly();
        unset($form['max_renewals']);
        $this->performAdminAction('PUT', route('admin.services.update', $this->service), $form + ['status' => 'active'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(5, $this->service->fresh()->max_renewals);
    }

    #[TestWith(['-1'])]
    #[TestWith(['0.5'])]
    #[TestWith(['many'])]
    public function test_a_maximum_that_is_not_a_positive_number_is_refused_with_its_field(string $typed): void
    {
        $this->performAdminAction('PUT', route('admin.services.update', $this->service), ['max_renewals' => $typed])->assertJsonValidationErrorFor('max_renewals');
        $this->performAdminAction('POST', route('admin.services.store'), ['max_renewals' => $typed])->assertJsonValidationErrorFor('max_renewals');
    }

    public function test_a_zero_recorded_earlier_still_lets_the_service_be_invoiced(): void
    {
        $this->service->forceFill(['renewals' => 2, 'max_renewals' => 0])->saveQuietly();

        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertSame(1, Invoice::count());
        $this->assertNotNull($this->service->fresh()->invoice_id);
    }

    public function test_staff_can_invoice_one_more_renewal_by_hand(): void
    {
        $this->service->forceFill(['renewals' => 2, 'max_renewals' => 2])->saveQuietly();

        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');

        $this->assertSame($invoice->id, $this->service->fresh()->invoice_id);
    }
}
