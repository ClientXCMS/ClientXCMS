<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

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

    public function test_a_product_is_ordered_in_a_currency_it_is_priced_in(): void
    {
        $product = $this->product(['monthly' => 10]);

        $this->assertFalse($product->hasPricesForCurrency('CAD'));
        $this->config($product, 'CAD', 'monthly')->assertSessionHas('error');

        $this->assertSame(0, Basket::getBasket()->fresh()->rows()->where('currency', 'CAD')->count());
    }

    public function test_a_product_is_ordered_for_a_billing_cycle_priced_in_the_chosen_currency(): void
    {
        $product = $this->product(['monthly' => 10], ['annually' => 100, 'onetime' => 50]);

        $this->config($product, 'EUR', 'annually')->assertSessionHas('error');
        $this->config($product, 'EUR', 'onetime')->assertSessionHas('error');

        $this->assertSame(0, Basket::getBasket()->fresh()->rows()->whereIn('billing', ['annually', 'onetime'])->count());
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

    public function test_the_checkout_keeps_rows_with_a_price_of_their_own(): void
    {
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $this->seed(\Database\Seeders\EmailTemplateSeeder::class);
        $customer = $this->customerWithBasket();
        $product = $this->product(['monthly' => 10], ['onetime' => 50]);
        $basket = Basket::where('user_id', $customer->id)->sole();
        BasketRow::create([
            'basket_id' => $basket->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'billing' => 'onetime',
            'currency' => 'EUR',
        ]);

        $this->checkout($customer);

        $this->assertSame(0, Invoice::where('customer_id', $customer->id)->count());
        $this->assertSame(0, BasketRow::where('basket_id', $basket->id)->count());
    }

    public function test_each_currency_of_a_product_is_ordered_at_its_own_price(): void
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
