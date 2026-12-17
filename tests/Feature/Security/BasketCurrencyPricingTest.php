<?php

namespace Tests\Feature\Security;

use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A basket row must be priced from the product's own pricing row for the chosen currency and billing cycle.
 * A customer could post a currency the product is not sold in (priced at another currency's amount) or a
 * cycle that only exists in another currency (silently priced at another cycle, onetime even at 0).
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
