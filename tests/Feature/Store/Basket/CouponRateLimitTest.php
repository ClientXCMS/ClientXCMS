<?php

namespace Tests\Feature\Store\Basket;

use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CouponRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET = 10;

    private function visitorBasketWithCoupon(): array
    {
        $basket = Basket::create(['user_id' => null, 'uuid' => 'aaaa-aaaa-aaaa-aaaa']);
        $product = $this->createProductModel();
        BasketRow::insert(['basket_id' => $basket->id, 'product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'options' => json_encode([])]);

        return [$basket, $this->createCoupon(), $product];
    }

    private function applyFrom(string $ip, string $code)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('front.store.basket.coupon'), ['coupon' => $code]);
    }

    public function test_a_visitor_can_apply_a_coupon_after_a_typo(): void
    {
        [$basket, $coupon] = $this->visitorBasketWithCoupon();

        $this->applyFrom('192.0.2.10', 'TYPO')->assertStatus(302)->assertSessionMissing('success');
        $this->applyFrom('192.0.2.10', $coupon->code)->assertStatus(302)->assertSessionHas('success', __('coupon.coupon_applied'));

        $this->assertSame($coupon->id, $basket->fresh()->coupon_id);
    }

    public function test_coupon_attempts_are_limited_per_visitor(): void
    {
        [$basket, $coupon] = $this->visitorBasketWithCoupon();

        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->applyFrom('192.0.2.10', 'GUESS-'.$i)->assertStatus(302);
        }

        $this->applyFrom('192.0.2.10', $coupon->code)->assertStatus(429);
        $this->assertNull($basket->fresh()->coupon_id);

        $this->applyFrom('192.0.2.20', $coupon->code)->assertSessionHas('success', __('coupon.coupon_applied'));
    }

    public function test_every_basket_route_taking_a_coupon_shares_the_budget_without_limiting_browsing(): void
    {
        [$basket, $coupon, $product] = $this->visitorBasketWithCoupon();
        $visitor = fn () => $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);

        for ($i = 0; $i < 5; $i++) {
            $this->applyFrom('192.0.2.10', 'GUESS-'.$i)->assertStatus(302);
        }
        for ($i = 5; $i < 8; $i++) {
            $visitor()->get(route('front.store.basket.show', ['coupon' => 'GUESS-'.$i]))->assertOk();
        }
        $visitor()->get(route('front.store.basket.config', ['product' => $product, 'coupon' => 'GUESS-8']))->assertOk();
        $visitor()->post(route('front.store.basket.config', ['product' => $product]), ['coupon' => 'GUESS-9'])->assertRedirect();

        $visitor()->get(route('front.store.basket.show', ['coupon' => $coupon->code]))->assertStatus(429);
        $this->assertNull($basket->fresh()->coupon_id);
        $visitor()->get(route('front.store.basket.show'))->assertOk();
    }
}
