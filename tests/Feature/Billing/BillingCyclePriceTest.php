<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** A billing cycle is charged at its own price, or at another one brought to its length. */
class BillingCyclePriceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'add_setupfee_on_upgrade' => 'false', 'minimum_days_to_force_renewal_with_upgrade' => 3]);
        foreach (['balance', 'bank_transfert'] as $uuid) {
            Gateway::updateOrCreate(['uuid' => $uuid], ['name' => $uuid, 'status' => 'active', 'minimal_amount' => 0]);
        }
        GatewayService::forgotAvailable();
        $this->customer = Customer::factory()->create(['balance' => 1000]);
        $this->customer->markEmailAsVerified();
    }

    public function test_a_service_changes_to_the_cycles_priced_in_its_currency(): void
    {
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'quarterly' => 27]);
        $this->createPriceModel($product->id, 'EUR', ['monthly' => 10, 'annually' => 100]);
        $service = $this->service($product);

        $page = $this->actingAs($this->customer)->get(route('front.services.renewal', ['service' => $service]))->assertOk();
        $page->assertSee('value="quarterly"', false)->assertDontSee('value="annually"', false);
        $this->changeCycle($service, 'annually')->assertSessionHasErrors('billing');
        $this->assertSame('monthly', $service->fresh()->billing);
        $this->assertDatabaseCount('invoices', 0);

        $this->changeCycle($service, 'quarterly')->assertSessionHasNoErrors();
        $this->assertSame('quarterly', $service->fresh()->billing);
        $this->assertEqualsWithDelta(27, (float) Invoice::sole()->total, 0.001);
    }

    public function test_a_product_priced_in_another_currency_only_offers_no_cycle(): void
    {
        $product = $this->createProductModel('active', 10, []);
        $this->createPriceModel($product->id, 'EUR', ['monthly' => 10, 'annually' => 100]);
        $service = $this->service($product);

        $this->changeCycle($service, 'annually')->assertSessionHasErrors('billing');

        $this->assertSame('monthly', $service->fresh()->billing);
    }

    public function test_a_service_with_its_own_prices_keeps_the_cycles_it_is_billed_with(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 10, 'annually' => 100]));
        $this->createPriceModel($service->id, 'EUR', ['monthly' => 7, 'quarterly' => 20], 'service');
        PricingService::forgot();

        $this->changeCycle($service, 'annually')->assertSessionHasErrors('billing');
        $this->changeCycle($service, 'quarterly')->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(20, (float) Invoice::sole()->total, 0.001);
    }

    #[TestWith(['annually', ['monthly' => 50], 1])]
    #[TestWith(['annually', ['monthly' => 50, 'annually' => 500], 0])]
    #[TestWith(['annually', ['onetime' => 50], 0])]
    #[TestWith(['annually', ['monthly' => 0], 0])]
    public function test_staff_are_told_when_a_service_renews_without_a_price_for_its_cycle(string $billing, array $prices, int $warnings): void
    {
        $service = $this->service($this->createProductModel('active', 10, $prices), $billing);
        $told = [];
        Log::listen(function (MessageLogged $log) use (&$told) {
            $told[] = [$log->level, $log->context];
        });

        $invoice = ServiceService::createRenewalInvoice($service, $billing);

        $this->assertSame(1, $invoice->items()->where('type', 'renewal')->count());
        $this->assertSame(array_fill(0, $warnings, ['warning', ['service_id' => $service->id, 'billing' => $billing]]), $told);
    }

    /** A year at 50 a month costs twelve of them, and a month at 15 a week costs 52 weeks out of 12. */
    #[TestWith(['annually', 60, ['monthly' => 50]])]
    #[TestWith(['monthly', 5, ['annually' => 600]])]
    #[TestWith(['monthly', 20, ['weekly' => 15]])]
    #[TestWith(['weekly', 3, ['monthly' => 58]])]
    #[TestWith(['annually', 60, ['monthly' => 50, 'annually' => 600]])]
    public function test_an_upgrade_reads_the_price_of_a_product_sold_for_another_cycle_over_its_own_length(string $billing, float $current, array $prices): void
    {
        $this->travelTo(now()->startOfMinute());
        $service = $this->service($this->createProductModel('active', 10, [$billing => $current]), $billing);
        $product = $this->createProductModel('active', 10, $prices);
        PricingService::forgot();

        $this->askUpgrade($service, $product)->assertSessionMissing('error');

        $this->assertEqualsWithDelta(round(20 / (int) now()->format('t') * 45, 2), (float) Invoice::sole()->total, 0.01);
    }

    public function test_an_upgrade_to_a_cheaper_product_costs_nothing(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 50]));

        $invoice = InvoiceService::createInvoiceFromUpgrade($service, $this->createProductModel('active', 10, ['monthly' => 40]));

        $this->assertEqualsWithDelta(0, (float) $invoice->total, 0.001);
    }

    public function test_an_upgrade_that_renews_the_service_takes_a_product_sold_for_its_cycle(): void
    {
        $small = $this->createProductModel('active', 10, ['monthly' => 5, 'annually' => 50]);
        $monthlyOnly = $this->createProductModel('active', 10, ['monthly' => 50]);
        $yearly = $this->service($small, 'annually', 2);
        $this->assertFalse($yearly->canUpgrade(), 'nothing to offer: no upgrade button');
        $big = $this->createProductModel('active', 10, ['monthly' => 60, 'annually' => 600]);
        PricingService::forgot();
        $this->assertTrue($yearly->canUpgrade());

        $this->askUpgrade($yearly, $monthlyOnly)->assertRedirect(route('front.services.upgrade', ['service' => $yearly->uuid]))->assertSessionHas('error');
        $this->assertDatabaseCount('upgrades', 0);
        $this->assertDatabaseCount('invoices', 0);
        $offered = $this->actingAs($this->customer)->get(route('front.services.upgrade', ['service' => $yearly->uuid]))->assertOk()->viewData('products');
        $this->assertSame([$big->id], $offered->pluck('id')->all());

        $this->askUpgrade($yearly, $big)->assertSessionMissing('error');
        $this->askUpgrade($this->service($small, 'monthly', 2), $monthlyOnly)->assertSessionMissing('error');
        $this->assertDatabaseCount('upgrades', 2);
    }

    public function test_a_service_paid_once_takes_a_product_sold_once(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['onetime' => 0]), 'onetime');
        $service->update(['expires_at' => null]);
        $monthlyOnly = $this->createProductModel('active', 10, ['monthly' => 50]);
        $soldOnce = $this->createProductModel('active', 10, ['monthly' => 50, 'onetime' => 500]);
        PricingService::forgot();

        $this->askUpgrade($service, $monthlyOnly)->assertSessionHas('error');
        $this->assertDatabaseCount('invoices', 0);

        $this->askUpgrade($service, $soldOnce)->assertSessionMissing('error');
        $this->assertEqualsWithDelta(500, (float) Invoice::sole()->total, 0.001);
    }

    public function test_an_upgrade_takes_a_product_sold_in_the_currency_of_the_service(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 5]));
        $other = $this->createProductModel('active', 10, []);
        $this->createPriceModel($other->id, 'EUR', ['monthly' => 50]);
        $this->createProductModel('active', 10, ['monthly' => 50]);
        PricingService::forgot();

        $this->askUpgrade($service, $other)->assertSessionHas('error');

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_staff_invoice_an_upgrade_the_service_can_pay_and_apply_any_other_without_invoice(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['annually' => 50]), 'annually', 2);
        $monthlyOnly = $this->createProductModel('active', 10, ['monthly' => 50]);
        PricingService::forgot();
        $upgrade = fn (string $type) => $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $service]), ['product_id' => $monthlyOnly->id, 'type' => $type]);

        $upgrade('invoice')->assertRedirect()->assertSessionHas('error', __('client.alerts.service_upgrade_not_allowed'));
        $this->assertDatabaseCount('upgrades', 0);
        $this->assertDatabaseCount('invoices', 0);

        $upgrade('no_invoice')->assertRedirect()->assertSessionHas('success');
        $this->assertSame($monthlyOnly->id, $service->fresh()->product_id);
    }

    public function test_a_paid_upgrade_not_delivered_yet_limits_the_cycles_to_those_of_the_new_product(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 5, 'quarterly' => 14, 'annually' => 50]));
        $big = $this->createProductModel('active', 10, ['monthly' => 50, 'quarterly' => 140]);
        PricingService::forgot();
        $invoice = InvoiceService::createInvoiceFromUpgrade($service, $big);
        $cycles = fn () => collect(Service::find($service->id)->billingCyclesAvailable())->pluck('recurring')->all();
        $this->assertContains('annually', $cycles());

        $invoice->complete();

        $this->assertEqualsCanonicalizing(['monthly', 'quarterly'], $cycles());
        $this->changeCycle(Service::find($service->id), 'annually')->assertSessionHasErrors('billing');

        // Moved to another product since, the service follows that one.
        $other = $this->createProductModel('active', 10, ['monthly' => 5, 'annually' => 50]);
        PricingService::forgot();
        Service::find($service->id)->update(['product_id' => $other->id]);
        $this->assertEqualsCanonicalizing(['monthly', 'annually'], $cycles());
    }

    #[TestWith(['cancelled_at'])]
    #[TestWith(['refunded_at'])]
    public function test_an_upgrade_no_longer_awaited_leaves_the_cycles_of_the_service_as_they_are(string $closed): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 5, 'quarterly' => 14, 'annually' => 50]), 'quarterly');
        $big = $this->createProductModel('active', 10, ['monthly' => 50]);
        PricingService::forgot();
        $invoice = InvoiceService::createInvoiceFromUpgrade($service, $big);
        $invoice->complete();
        $cycles = fn () => collect(Service::find($service->id)->billingCyclesAvailable())->pluck('recurring')->all();
        $this->assertEqualsCanonicalizing(['monthly', 'quarterly'], $cycles());

        $invoice->items()->where('type', 'upgrade')->update([$closed => now()]);

        $this->assertContains('annually', $cycles());
    }

    public function test_a_service_with_its_own_price_keeps_its_cycles_after_a_paid_upgrade(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 5]));
        $this->createPriceModel($service->id, 'USD', ['monthly' => 4, 'annually' => 40], 'service');
        $big = $this->createProductModel('active', 10, ['monthly' => 50]);
        PricingService::forgot();
        InvoiceService::createInvoiceFromUpgrade($service, $big)->complete();

        $this->assertContains('annually', collect(Service::find($service->id)->billingCyclesAvailable())->pluck('recurring')->all());
    }

    private function askUpgrade(Service $service, Product $product): TestResponse
    {
        return $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $service->uuid, 'product' => $product->id]));
    }

    private function service(Product $product, string $billing = 'monthly', int $days = 20): Service
    {
        $service = $this->createServiceModel($this->customer->id, 'active', []);
        $service->update(['product_id' => $product->id, 'billing' => $billing, 'expires_at' => now()->addDays($days)->startOfMinute()]);
        PricingService::forgot();

        return Service::find($service->id);
    }

    private function changeCycle(Service $service, string $billing): TestResponse
    {
        return $this->actingAs($this->customer)->post(route('front.services.billing', ['service' => $service]), ['billing' => $billing, 'pay' => 1, 'gateway' => 'bank_transfert']);
    }
}
