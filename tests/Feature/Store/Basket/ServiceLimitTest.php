<?php

namespace Tests\Feature\Store\Basket;

use App\Models\Account\Customer;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "N services per customer" counts the units of the basket, whatever route put them there.
 */
class ServiceLimitTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Basket $basket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = $this->createCustomerModel();
        $this->basket = $this->createBasketForCustomer($this->customer);
        $this->actingAs($this->customer);
    }

    private function product(string $limit, int $stock = 10): Product
    {
        $product = $this->createProductModel('active', $stock, ['monthly' => 10]);
        $product->attachMetadata('allow_only_as_much_services', $limit);
        PricingService::forgot();

        return Product::find($product->id);
    }

    private function changeQuantity(Product $product, string $direction = 'plus'): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('front.store.basket.quantity', ['product' => $product]), [$direction => 1]);
    }

    private function quantity(Product $product): int
    {
        return (int) BasketRow::where('product_id', $product->id)->sum('quantity');
    }

    public function test_the_quantity_route_stops_at_the_limit(): void
    {
        $product = $this->product('all:2');
        $this->post(route('front.store.basket.config', ['product' => $product]), ['billing' => 'monthly', 'currency' => 'USD'])->assertSessionMissing('error');

        $this->changeQuantity($product)->assertSessionMissing('error');
        $this->assertSame(2, $this->quantity($product));
        $this->changeQuantity($product)->assertSessionHas('error');
        $this->assertSame(2, $this->quantity($product));
        $this->assertTrue(Basket::find($this->basket->id)->checkValid());
        $this->changeQuantity($product, 'minus')->assertSessionMissing('error');
        $this->assertSame(1, $this->quantity($product));
    }

    public function test_the_quantity_route_does_not_add_a_product_to_the_basket(): void
    {
        $product = $this->product('all:1');
        $this->createServiceModel($this->customer->id, 'active', [])->update(['product_id' => $product->id]);

        $this->changeQuantity($product)->assertRedirect(route('front.store.basket.show'))->assertSessionHas('error');
        $this->delete(route('front.store.basket.remove', ['product' => $product]));

        $this->assertSame(0, BasketRow::count());
    }

    public function test_the_limit_is_checked_again_before_the_order(): void
    {
        // Same rule for an unlimited stock.
        foreach ([10, -1] as $stock) {
            $product = $this->product('all:2', $stock);
            $this->createServiceModel($this->customer->id, 'active', [])->update(['product_id' => $product->id]);
            $this->basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);
            $this->assertTrue(Basket::find($this->basket->id)->checkValid());

            // A second line of the same product, as left by the merge of two baskets.
            $this->basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);

            $this->assertFalse(Basket::find($this->basket->id)->checkValid());
            $this->assertTrue(Basket::find($this->basket->id)->checkValid());
            $this->assertSame(1, $this->quantity($product), 'only the line above the limit is removed');
        }
    }
}
