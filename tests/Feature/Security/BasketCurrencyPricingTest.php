<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Pricing;
use App\Models\Store\Product;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The store currency sells a product with the prices it has, any other currency only with prices of its own.
 */
class BasketCurrencyPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        session()->flush();
        session()->start();
        Basket::$basket = null;
        $uuid = 'basket-currency-pricing';
        session()->put('basket_uuid', $uuid);
        Basket::create(['user_id' => null, 'uuid' => $uuid, 'completed_at' => null]);
    }

    private function product(array $eur, array $usd = []): Product
    {
        $product = $this->createProductModel('active', 1, []);
        if ($eur !== []) {
            $this->createPriceModel($product->id, 'EUR', $eur);
        }
        if ($usd !== []) {
            $this->createPriceModel($product->id, 'USD', $usd);
        }

        return $product;
    }

    private function config(Product $product, string $currency, string $billing)
    {
        return $this->post(route('front.store.basket.config', ['product' => $product]), [
            'currency' => $currency,
            'billing' => $billing,
            'quantity' => 1,
        ]);
    }

    private function customerWithBasket(): Customer
    {
        $customer = $this->createCustomerModel();
        $customer->markEmailAsVerified();
        Basket::query()->delete();
        Basket::$basket = null;
        $this->createBasketForCustomer($customer);

        return $customer;
    }

    private function checkout(Customer $customer): void
    {
        $this->actingAs($customer)->post(route('front.store.basket.checkout'), ['gateway' => 'balance']
            + $customer->only(['firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'phone', 'region', 'country']))->assertRedirect();
    }

    public function test_currency_without_its_own_pricing_row_is_refused(): void
    {
        $product = $this->product(['monthly' => 10]);

        $this->assertFalse($product->hasPricesForCurrency('CAD'));
        $this->config($product, 'CAD', 'monthly')->assertSessionHas('error');

        $this->assertSame(0, Basket::getBasket()->fresh()->rows()->where('currency', 'CAD')->count());
    }

    public function test_billing_cycle_only_priced_in_another_currency_is_refused(): void
    {
        $product = $this->product(['monthly' => 10], ['annually' => 100, 'onetime' => 50]);

        $this->config($product, 'EUR', 'annually')->assertSessionHas('error');
        $this->config($product, 'EUR', 'onetime')->assertSessionHas('error');

        $this->assertSame(0, Basket::getBasket()->fresh()->rows()->whereIn('billing', ['annually', 'onetime'])->count());
    }

    public function test_checkout_drops_a_row_without_exact_pricing(): void
    {
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $customer = $this->createCustomerModel();
        $customer->markEmailAsVerified();
        $product = $this->product(['monthly' => 10], ['onetime' => 50]);
        Basket::query()->delete();
        Basket::$basket = null;
        $basket = $this->createBasketForCustomer($customer);
        BasketRow::create([
            'basket_id' => $basket->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'billing' => 'onetime',
            'currency' => 'EUR',
        ]);

        $this->actingAs($customer)->post(route('front.store.basket.checkout'), [
            'gateway' => 'balance',
            'firstname' => $customer->firstname,
            'lastname' => $customer->lastname,
            'address' => $customer->address,
            'address2' => $customer->address2,
            'city' => $customer->city,
            'zipcode' => $customer->zipcode,
            'phone' => $customer->phone,
            'region' => $customer->region,
            'country' => $customer->country,
        ])->assertRedirect();

        $this->assertSame(0, Invoice::where('customer_id', $customer->id)->count());
        $this->assertSame(0, BasketRow::where('basket_id', $basket->id)->count());
    }

    public function test_the_store_currency_sells_a_product_with_the_prices_it_has(): void
    {
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $customer = $this->customerWithBasket();
        $product = $this->product([], ['monthly' => 12, 'setup_monthly' => 3, 'annually' => 100]);
        $this->assertSame('EUR', currency());
        $this->actingAs($customer);

        $page = $this->get(route('front.store.basket.config', ['product' => $product]))->assertOk();
        $this->assertEquals(['monthly' => 12.0, 'annually' => 100.0], collect($page->viewData('pricings'))->pluck('price', 'recurring')->all());
        $preview = $this->postJson(route('front.store.basket.config.preview', ['product' => $product]), ['currency' => 'EUR', 'billing' => 'monthly', 'quantity' => 1])
            ->assertOk()->json('totals');
        $this->config($product, 'EUR', 'monthly')->assertSessionHas('success');
        $this->checkout($customer);

        $invoice = Invoice::where('customer_id', $customer->id)->sole();
        $this->assertSame('EUR', $invoice->currency);
        $this->assertEquals([15.0, 3.0, 18.0], [(float) $invoice->subtotal, (float) $invoice->tax, (float) $invoice->total]);
        $this->assertEquals([$invoice->subtotal, $invoice->tax, $invoice->total], [$preview['first_payment_ht'], $preview['tax'], $preview['total']]);

        // The service renews at the price it was sold at.
        $service = $this->createServiceModel($customer->id, 'active', []);
        $service->update(['product_id' => $product->id, 'currency' => 'EUR', 'billing' => 'monthly']);
        $renewal = ServiceService::createRenewalInvoice($service->fresh(), 'monthly');
        $this->assertEquals(['EUR', 12.0], [$renewal->currency, (float) $renewal->subtotal]);
    }

    public function test_another_currency_sells_a_product_with_prices_of_its_own_only(): void
    {
        $product = $this->product([], ['monthly' => 12]);

        $this->postJson(route('front.store.basket.config.preview', ['product' => $product]), ['currency' => 'CAD', 'billing' => 'monthly', 'quantity' => 1])
            ->assertUnprocessable();
        $this->postJson(route('front.store.basket.config.preview', ['product' => $product]), ['currency' => 'USD', 'billing' => 'monthly', 'quantity' => 1])
            ->assertOk();
        $this->config($product, 'CAD', 'monthly')->assertSessionHas('error');

        $this->assertSame(0, Basket::getBasket()->fresh()->rows()->where('currency', 'CAD')->count());
    }

    public function test_the_store_currency_sells_the_billing_cycles_of_the_prices_it_uses(): void
    {
        $product = $this->product([], ['monthly' => 12, 'setup_monthly' => 3]);
        $this->createPriceModel($product->id, 'GBP', ['annually' => 90]);

        $this->assertTrue($product->hasPriceFor('EUR', 'monthly'));
        $this->assertFalse($product->hasPriceFor('EUR', 'annually'));
        $this->assertFalse($product->hasPriceFor('EUR', 'setup_monthly'));
        $this->config($product, 'EUR', 'annually')->assertSessionHas('error');

        $this->assertSame(0, Basket::getBasket()->fresh()->rows()->where('billing', 'annually')->count());
    }

    public function test_a_product_without_any_price_is_not_on_sale(): void
    {
        $this->get(route('front.store.basket.add', ['product' => $this->product([])]))->assertSessionHas('error', __('store.basket.no_prices'));
    }

    public function test_the_store_currency_sells_an_option_with_the_prices_it_has(): void
    {
        $product = $this->product([], ['monthly' => 12]);
        $option = $this->createOptionModel();
        $option->update(['required' => true]);
        $option->products()->save($product);
        Pricing::where(['related_type' => 'config_option', 'related_id' => $option->id])->update(['currency' => 'USD']);
        PricingService::forgot();

        $this->assertSame([$option->id], $product->optionsSoldIn('EUR')->pluck('id')->all());
        $this->assertSame([], $product->optionsSoldIn('CAD')->pluck('id')->all());
    }

    public function test_the_prices_of_the_store_currency_are_shown_in_it(): void
    {
        $product = $this->product([], ['monthly' => 12]);
        $start = $product->group->startPrice('monthly', 'EUR');

        $this->assertSame(['EUR'], collect($product->pricingIn('EUR'))->pluck('currency')->all());
        $this->assertEquals([12.0, 'EUR'], [$start->price, $start->currency]);
        $this->assertSame([], $product->pricingIn('CAD'));
    }

    public function test_the_price_set_in_the_store_currency_comes_before_an_older_one_in_another_currency(): void
    {
        $product = $this->product([], ['monthly' => 12]);
        $this->createPriceModel($product->id, 'EUR', ['monthly' => 10]);

        $this->assertEquals([10.0, 'EUR'], [$product->getPriceByCurrency('EUR', 'monthly')->price, $product->getPriceByCurrency('EUR', 'monthly')->currency]);
    }

    public function test_store_currency_with_its_own_pricing_is_still_accepted(): void
    {
        $product = $this->product(['monthly' => 10, 'annually' => 100], ['monthly' => 12]);

        $this->config($product, 'EUR', 'annually')
            ->assertRedirect(route('front.store.basket.show'))
            ->assertSessionHas('success');

        $row = Basket::getBasket()->fresh()->rows->first();
        $this->assertSame('annually', $row->billing);
        $this->assertSame('EUR', $row->currency);
        $this->assertTrue($row->hasValidPricing());
        $this->assertSame('annually', $row->getUnitPrice()->recurring);
        $this->assertEquals(100.0, (float) $row->getUnitPrice()->price_ht);

        $this->config($product, 'USD', 'monthly')
            ->assertRedirect(route('front.store.basket.show'))
            ->assertSessionHas('success');
        $row = Basket::getBasket()->fresh()->rows->first();
        $this->assertSame('USD', $row->currency);
        $this->assertSame('USD', $row->getUnitPrice()->currency);
        $this->assertEquals(12.0, (float) $row->getUnitPrice()->price_ht);
    }
}
