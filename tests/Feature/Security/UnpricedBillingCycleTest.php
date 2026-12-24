<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A price that does not exist for a billing cycle is displayed with the price of another cycle. It must never
 * be charged that way: a year would be sold at the price of a month.
 */
class UnpricedBillingCycleTest extends TestCase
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
        \App\Services\Store\GatewayService::forgotAvailable();
        $this->customer = Customer::factory()->create(['balance' => 1000]);
        $this->customer->markEmailAsVerified();
    }

    private function order(Product $product, string $billing, array $options): \Illuminate\Testing\TestResponse
    {
        PricingService::forgot();

        return $this->actingAs($this->customer)
            ->from(route('front.store.basket.config', ['product' => $product]))
            ->post(route('front.store.basket.config', ['product' => $product]), ['billing' => $billing, 'currency' => 'USD', 'options' => $options]);
    }

    private function service(Product $product, string $billing = 'monthly', int $days = 20): Service
    {
        $service = $this->createServiceModel($this->customer->id, 'active', []);
        $service->update(['product_id' => $product->id, 'billing' => $billing, 'expires_at' => now()->addDays($days)->startOfMinute()]);
        PricingService::forgot();

        return Service::find($service->id);
    }

    private function changeCycle(Service $service, string $billing): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->post(route('front.services.billing', ['service' => $service]), ['billing' => $billing, 'pay' => 1, 'gateway' => 'bank_transfert']);
    }

    public function test_an_option_without_a_price_for_the_ordered_cycle_is_refused(): void
    {
        $this->createBasketForCustomer($this->customer);
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'annually' => 100]);
        $this->createOptionModel('text', 'extra_ram', ['monthly' => 3])->products()->save($product);

        $this->order($product, 'annually', ['extra_ram' => 'yes'])->assertSessionHas('error');
        $this->assertSame(0, BasketRow::where('product_id', $product->id)->count());

        // The same option is fine for the cycle it is priced for, and the product is fine without it.
        $this->order($product, 'monthly', ['extra_ram' => 'yes'])->assertSessionMissing('error');
        $this->order($product, 'annually', [])->assertSessionMissing('error');
    }

    public function test_the_chosen_value_of_a_list_is_the_one_that_needs_a_price(): void
    {
        $this->createBasketForCustomer($this->customer);
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'annually' => 100]);
        $option = $this->createOptionModel(ConfigOption::TYPE_DROPDOWN, 'location', ['monthly' => 3]);
        $option->products()->save($product);

        $this->order($product, 'annually', ['location' => $option->options()->first()->value])->assertSessionHas('error');
        $this->order($product, 'monthly', ['location' => $option->options()->first()->value])->assertSessionMissing('error');
    }

    public function test_a_one_time_option_is_still_sold_with_any_cycle(): void
    {
        $basket = $this->createBasketForCustomer($this->customer);
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'annually' => 100]);
        $this->createOptionModel('text', 'setup_help', ['onetime' => 25])->products()->save($product);

        $this->order($product, 'annually', ['setup_help' => 'yes'])->assertSessionMissing('error');

        BasketRow::query()->delete();
        // A basket of its own: the site may have used one left by another test under the same fixed uuid.
        $basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'annually', 'currency' => 'USD', 'options' => json_encode(['setup_help' => 'yes'])]);
        $basket = Basket::find($basket->id);
        $this->assertTrue($basket->checkValid());
        $invoice = InvoiceService::createInvoiceFromBasket($basket, Gateway::where('uuid', 'balance')->first());
        $this->assertEqualsWithDelta(125, (float) $invoice->total, 0.001);
    }

    public function test_a_basket_filled_before_the_price_was_checked_is_not_ordered(): void
    {
        $basket = $this->createBasketForCustomer($this->customer);
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'annually' => 100]);
        $this->createOptionModel('text', 'extra_ram', ['monthly' => 3])->products()->save($product);
        PricingService::forgot();
        $basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'annually', 'currency' => 'USD', 'options' => json_encode(['extra_ram' => 'yes'])]);

        $this->assertFalse(Basket::find($basket->id)->checkValid());
    }

    public function test_an_upgrade_to_a_product_without_the_cycle_of_the_service_is_refused(): void
    {
        $small = $this->createProductModel('active', 10, ['monthly' => 5, 'annually' => 50]);
        $monthlyOnly = $this->createProductModel('active', 10, ['monthly' => 50]);
        $yearly = $this->service($small, 'annually');

        $this->assertFalse($yearly->canUpgrade(), 'nothing to offer: no upgrade button');
        $big = $this->createProductModel('active', 10, ['monthly' => 60, 'annually' => 600]);
        PricingService::forgot();
        $this->assertTrue($yearly->canUpgrade());

        $this->actingAs($this->customer)
            ->get(route('front.services.upgrade_process', ['service' => $yearly->uuid, 'product' => $monthlyOnly->id]))
            ->assertRedirect(route('front.services.upgrade', ['service' => $yearly->uuid]))->assertSessionHas('error');
        $this->assertDatabaseCount('upgrades', 0);
        $this->assertDatabaseCount('invoices', 0);
        $offered = $this->actingAs($this->customer)->get(route('front.services.upgrade', ['service' => $yearly->uuid]))->assertOk()->viewData('products');
        $this->assertSame([$big->id], $offered->pluck('id')->all());

        $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $yearly->uuid, 'product' => $big->id]))->assertSessionMissing('error');
        $monthly = $this->service($small, 'monthly');
        $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $monthly->uuid, 'product' => $monthlyOnly->id]))->assertSessionMissing('error');
        $this->assertDatabaseCount('upgrades', 2);
    }

    public function test_the_cycle_of_a_service_cannot_change_to_one_its_options_are_not_priced_for(): void
    {
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'quarterly' => 30, 'annually' => 100]);
        $option = $this->createOptionModel('text', 'extra_ram', ['monthly' => 3, 'quarterly' => 9]);
        $service = $this->service($product);
        $line = $service->configoptions()->create(['config_option_id' => $option->id, 'key' => 'extra_ram', 'value' => 'yes', 'quantity' => 1, 'expires_at' => $service->expires_at]);
        $this->createPriceModel($line->id, 'USD', ['monthly' => 3, 'quarterly' => 9], 'config_options_service');
        PricingService::forgot();

        $this->changeCycle($service, 'annually')->assertSessionHasErrors('billing');
        $this->assertSame('monthly', $service->fresh()->billing);
        $this->assertDatabaseCount('invoices', 0);

        $this->changeCycle($service, 'quarterly')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(39, (float) Invoice::firstOrFail()->total, 0.001);
    }

    public function test_the_cycle_of_a_service_cannot_change_to_one_priced_in_another_currency_only(): void
    {
        $product = $this->createProductModel('active', 10, ['monthly' => 10]);
        $this->createPriceModel($product->id, 'EUR', ['monthly' => 10, 'annually' => 100]);
        $service = $this->service($product);

        $this->changeCycle($service, 'annually')->assertSessionHasErrors('billing');

        $this->assertSame('monthly', $service->fresh()->billing);
        $this->changeCycle($service, 'monthly')->assertSessionHasNoErrors();
    }

    public function test_a_paid_upgrade_not_delivered_yet_limits_the_cycles_to_those_of_the_new_product(): void
    {
        $small = $this->createProductModel('active', 10, ['monthly' => 5, 'annually' => 50]);
        $big = $this->createProductModel('active', 10, ['monthly' => 50]);
        $service = $this->service($small);
        InvoiceService::createInvoiceFromUpgrade($service, $big)->complete();
        $this->assertFalse(Upgrade::first()->upgraded);

        $this->changeCycle(Service::find($service->id), 'annually')->assertSessionHasErrors('billing');
    }

    public function test_an_existing_service_without_a_price_for_its_cycle_keeps_its_renewals_and_staff_are_warned(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 50]), 'annually');
        Log::spy();

        $invoice = ServiceService::createRenewalInvoice($service, 'annually');

        $this->assertEqualsWithDelta(50, (float) $invoice->total, 0.001);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ($context['service_id'] ?? null) === $service->id)->once();
    }

    public function test_a_service_whose_option_has_no_price_for_its_cycle_can_still_be_renewed_from_its_page(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 10, 'quarterly' => 30, 'annually' => 100]), 'annually');
        $option = $this->createOptionModel('text', 'extra_ram', ['monthly' => 3]);
        $line = $service->configoptions()->create(['config_option_id' => $option->id, 'key' => 'extra_ram', 'value' => 'yes', 'quantity' => 1, 'expires_at' => $service->expires_at]);
        $this->createPriceModel($line->id, 'USD', ['monthly' => 3], 'config_options_service');
        PricingService::forgot();

        $this->assertEqualsCanonicalizing(['monthly', 'annually'], collect($service->fresh()->billingCyclesAvailable())->pluck('recurring')->all());
        $this->changeCycle($service, 'annually')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_an_upgrade_never_has_a_negative_price(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 50]));

        $invoice = InvoiceService::createInvoiceFromUpgrade($service, $this->createProductModel('active', 10, ['monthly' => 40]));

        $this->assertEqualsWithDelta(0, (float) $invoice->total, 0.001);
    }
}
