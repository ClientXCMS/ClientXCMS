<?php

namespace Tests\Feature\Store\Basket;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CouponRefusalMessageTest extends TestCase
{
    use RefreshDatabase;

    private Basket $basket;

    private Product $product;

    private function basketFor(?Customer $customer = null): void
    {
        $this->basket = Basket::create(['user_id' => $customer?->id, 'uuid' => 'aaaa-aaaa-aaaa-aaaa']);
        $this->product = $this->createProductModel();
        BasketRow::insert(['basket_id' => $this->basket->id, 'product_id' => $this->product->id, 'quantity' => 1, 'billing' => 'monthly', 'options' => json_encode([])]);
        if ($customer !== null) {
            $customer->attachMetadata('basket_uuid', 'aaaa-aaaa-aaaa-aaaa');
            $this->be($customer);
        }
    }

    private function apply(string $code): TestResponse
    {
        return $this->post(route('front.store.basket.coupon'), ['coupon' => $code]);
    }

    private function assertRefusedWithTheSingleMessage(TestResponse $response): void
    {
        $response->assertStatus(302);
        $response->assertSessionMissing('success');
        $this->assertSame(__('coupon.invalid_or_not_applicable'), session('error'));
        $this->assertNull($this->basket->fresh()->coupon_id);
    }

    public function test_an_unknown_code_gets_the_single_message(): void
    {
        $this->basketFor();

        $this->assertRefusedWithTheSingleMessage($this->apply('UNKNOWN-CODE'));
    }

    public function test_a_coupon_not_started_yet_gets_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'SOON', 'start_at' => now()->addDay()]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_an_expired_coupon_gets_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'OVER', 'end_at' => now()->subDay()]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_coupon_kept_for_another_customer_gets_the_single_message(): void
    {
        $this->basketFor($this->createCustomerModel());
        $coupon = $this->createCoupon(['code' => 'PRIVATE', 'customer_id' => $this->createCustomerModel()->id]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_first_order_coupon_gets_the_single_message_after_a_paid_order(): void
    {
        $customer = $this->createCustomerModel();
        Invoice::factory(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID])->create();
        $this->basketFor($customer);
        $coupon = $this->createCoupon(['code' => 'WELCOME', 'first_order_only' => true]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_used_up_coupon_gets_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'LIMITED', 'max_uses' => 1, 'usages' => 1]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_coupon_used_up_by_this_customer_gets_the_single_message(): void
    {
        $customer = $this->createCustomerModel();
        $this->basketFor($customer);
        $coupon = $this->createCoupon(['code' => 'ONCE', 'max_uses_per_customer' => 1]);
        $coupon->usages()->create(['customer_id' => $customer->id, 'used_at' => now(), 'amount' => 10]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_coupon_above_the_basket_amount_gets_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'BIGORDER', 'minimum_order_amount' => 100]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_coupon_needing_another_product_gets_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'BUNDLE', 'products_required' => [$this->createProductModel()->id]]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_coupon_for_other_products_gets_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'OTHERS']);
        $coupon->products()->attach($this->createProductModel()->id);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_a_coupon_without_price_for_the_basket_gets_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'YEARLY', 'is_global' => true], ['annually' => 10]);

        $this->assertRefusedWithTheSingleMessage($this->apply($coupon->code));
    }

    public function test_every_basket_entry_taking_a_coupon_gives_the_single_message(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'OVER', 'end_at' => now()->subDay()]);

        $this->get(route('front.store.basket.show', ['coupon' => $coupon->code]))->assertOk()->assertSessionMissing('success');
        $this->assertSame(__('coupon.invalid_or_not_applicable'), session('error'));
        session()->forget('error');
        $this->get(route('front.store.basket.config', ['product' => $this->product, 'coupon' => $coupon->code]))->assertOk();
        $this->assertSame(__('coupon.invalid_or_not_applicable'), session('error'));
        session()->forget('error');
        $this->post(route('front.store.basket.config', ['product' => $this->product]), ['currency' => 'USD', 'billing' => 'monthly', 'coupon' => $coupon->code])->assertRedirect();
        $this->assertSame(__('coupon.invalid_or_not_applicable'), session('error'));
        $this->assertNull($this->basket->fresh()->coupon_id);
    }

    public function test_a_valid_coupon_is_still_applied(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'VALID', 'is_global' => true]);

        $this->apply($coupon->code)->assertSessionHas('success', __('coupon.coupon_applied'))->assertSessionMissing('error');
        $this->assertSame($coupon->id, $this->basket->fresh()->coupon_id);
    }

    public function test_a_valid_coupon_from_a_product_link_is_kept_before_the_product_is_priced(): void
    {
        $this->basketFor();
        $coupon = $this->createCoupon(['code' => 'YEARLY', 'is_global' => true], ['annually' => 10]);

        $this->get(route('front.store.basket.config', ['product' => $this->product, 'coupon' => $coupon->code]))->assertOk();

        $this->assertSame($coupon->id, $this->basket->fresh()->coupon_id);
        $this->assertNull(session('error'));
    }

    public function test_the_refusal_message_names_no_reason(): void
    {
        $message = __('coupon.invalid_or_not_applicable');

        $this->assertNotSame('coupon.invalid_or_not_applicable', $message);
        foreach (['coupon_not_started', 'coupon_expired', 'first_order_only', 'coupon_max_uses', 'coupon_max_uses_per_customer', 'coupon_not_valid_product', 'coupon_not_applicable'] as $reason) {
            $this->assertNotSame(__('coupon.'.$reason), $message, $reason);
        }
    }
}
