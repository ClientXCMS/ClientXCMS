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
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * A billing cycle without a price of its own is never charged the price of another one as it is: that price is brought
 * to the length of the cycle, and what cannot be is not sold.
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

    #[TestWith(['text'])]
    #[TestWith([ConfigOption::TYPE_DROPDOWN])]
    public function test_an_option_priced_by_the_month_costs_twelve_of_them_for_a_year(string $type): void
    {
        $basket = $this->createBasketForCustomer($this->customer);
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'annually' => 100]);
        $option = $this->createOptionModel($type, 'extra_ram', ['monthly' => 10]);
        $option->products()->save($product);

        $this->order($product, 'annually', ['extra_ram' => $option->options()->first()?->value ?? 'yes'])->assertSessionMissing('error');

        $basket = Basket::find($basket->id);
        $this->assertTrue($basket->checkValid());
        $this->assertEqualsWithDelta(220, (float) InvoiceService::createInvoiceFromBasket($basket, Gateway::where('uuid', 'balance')->first())->total, 0.001);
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

    /** A year at 50 a month is not a year at 50, and a month at 15 a week is not a month at 15. */
    #[TestWith(['annually', 60, ['monthly' => 50]])]
    #[TestWith(['monthly', 5, ['annually' => 600]])]
    #[TestWith(['monthly', 20, ['weekly' => 15]])]
    #[TestWith(['weekly', 3, ['monthly' => 58]])]
    public function test_an_upgrade_reads_the_price_of_a_product_sold_for_another_cycle_over_its_own_length(string $billing, float $current, array $prices): void
    {
        $this->travelTo(now()->startOfMinute());
        $service = $this->service($this->createProductModel('active', 10, [$billing => $current]), $billing);
        $product = $this->createProductModel('active', 10, $prices);
        PricingService::forgot();

        $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $service->uuid, 'product' => $product->id]))->assertSessionMissing('error');

        $prorata = round(20 / (int) now()->format('t') * 45, 2);
        $this->assertEqualsWithDelta($prorata, (float) Invoice::sole()->total, 0.01);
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

        $process = fn (Service $service, Product $product) => $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $service->uuid, 'product' => $product->id]));
        $process($yearly, $monthlyOnly)->assertRedirect(route('front.services.upgrade', ['service' => $yearly->uuid]))->assertSessionHas('error');
        $this->assertDatabaseCount('upgrades', 0);
        $this->assertDatabaseCount('invoices', 0);
        $offered = $this->actingAs($this->customer)->get(route('front.services.upgrade', ['service' => $yearly->uuid]))->assertOk()->viewData('products');
        $this->assertSame([$big->id], $offered->pluck('id')->all());

        $process($yearly, $big)->assertSessionMissing('error');
        $process($this->service($small, 'monthly', 2), $monthlyOnly)->assertSessionMissing('error');
        $this->assertDatabaseCount('upgrades', 2);
    }

    public function test_a_service_paid_once_takes_a_product_sold_once(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['onetime' => 0]), 'onetime');
        $service->update(['expires_at' => null]);
        $monthlyOnly = $this->createProductModel('active', 10, ['monthly' => 50]);
        $soldOnce = $this->createProductModel('active', 10, ['monthly' => 50, 'onetime' => 500]);
        PricingService::forgot();
        $process = fn (Product $product) => $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $service->uuid, 'product' => $product->id]));

        $process($monthlyOnly)->assertSessionHas('error');
        $this->assertDatabaseCount('invoices', 0);

        $process($soldOnce)->assertSessionMissing('error');
        $this->assertEqualsWithDelta(500, (float) Invoice::sole()->total, 0.001);
    }

    public function test_the_options_of_a_service_follow_its_change_of_cycle(): void
    {
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'quarterly' => 30, 'annually' => 100]);
        $option = $this->createOptionModel('text', 'extra_ram', ['monthly' => 3, 'quarterly' => 9]);
        $service = $this->service($product);
        $line = $service->configoptions()->create(['config_option_id' => $option->id, 'key' => 'extra_ram', 'value' => 'yes', 'quantity' => 1, 'expires_at' => $service->expires_at]);
        $this->createPriceModel($line->id, 'USD', ['monthly' => 3, 'quarterly' => 9], 'config_options_service');
        PricingService::forgot();

        $this->changeCycle($service, 'quarterly')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(39, (float) Invoice::firstOrFail()->total, 0.001);

        $this->changeCycle($service, 'annually')->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(136, (float) Invoice::latest('id')->firstOrFail()->total, 0.001);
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

    public function test_an_upgrade_never_has_a_negative_price(): void
    {
        $service = $this->service($this->createProductModel('active', 10, ['monthly' => 50]));

        $invoice = InvoiceService::createInvoiceFromUpgrade($service, $this->createProductModel('active', 10, ['monthly' => 40]));

        $this->assertEqualsWithDelta(0, (float) $invoice->total, 0.001);
    }
}
