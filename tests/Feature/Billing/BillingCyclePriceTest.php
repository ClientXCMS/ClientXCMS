<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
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
