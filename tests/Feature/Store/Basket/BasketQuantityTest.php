<?php

namespace Tests\Feature\Store\Basket;

use App\Models\Store\Basket\Basket;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BasketQuantityTest extends TestCase
{
    use RefreshDatabase;

    private function quantityAfter(string $button, int $quantity, int $stock): ?int
    {
        $product = $this->createProductModel('active', $stock);
        Basket::getBasket()->rows()->create(['product_id' => $product->id, 'quantity' => $quantity, 'billing' => 'monthly', 'currency' => 'USD']);

        $this->post(route('front.store.basket.quantity', $product), [$button => ''])->assertRedirect(route('front.store.basket.show'));

        return Basket::getBasket()->rows()->first()?->quantity;
    }

    /** An offer without a stock limit is ordered like the others, up to 100 units. */
    #[TestWith(['plus', 1, 2])]
    #[TestWith(['minus', 3, 2])]
    #[TestWith(['plus', 99, 100])]
    #[TestWith(['minus', 1, null])]
    #[TestWith(['plus', 100, null])]
    public function test_the_buttons_change_the_quantity_of_an_unlimited_offer(string $button, int $quantity, ?int $expected): void
    {
        $this->assertSame($expected, $this->quantityAfter($button, $quantity, Product::UNLIMITED_STOCK));
    }

    /** What the store has left still bounds the quantity. */
    #[TestWith(['plus', 1, 2])]
    #[TestWith(['plus', 5, null])]
    public function test_the_stock_still_bounds_a_limited_offer(string $button, int $quantity, ?int $expected): void
    {
        $this->assertSame($expected, $this->quantityAfter($button, $quantity, 5));
    }
}
