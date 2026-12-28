<?php

namespace Tests\Feature\Store\Basket;

use App\Models\Admin\Setting;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Options are billed once per basket line, but every unit of the line is delivered with them.
 */
class OptionQuantityTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateSettings(['store_vat_enabled' => false]);
        $customer = $this->createCustomerModel();
        $this->createBasketForCustomer($customer);
        $this->product = $this->createProductModel('active', 10, ['monthly' => 10]);
        $this->createOptionModel('text', 'extra_ram', ['monthly' => 50])->products()->save($this->product);
        $this->createOptionModel('text', 'nickname', [])->products()->save($this->product);
        PricingService::forgot();
        $this->actingAs($customer);
    }

    private function configure(array $options): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('front.store.basket.config', ['product' => $this->product]), ['billing' => 'monthly', 'currency' => 'USD', 'options' => $options]);
    }

    private function changeQuantity(string $direction): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('front.store.basket.quantity', ['product' => $this->product]), [$direction => 1]);
    }

    private function row(): ?BasketRow
    {
        return BasketRow::where('product_id', $this->product->id)->first();
    }

    public function test_a_line_with_a_paid_option_holds_one_unit(): void
    {
        $this->configure(['extra_ram' => 'yes'])->assertSessionMissing('error');

        $this->changeQuantity('plus')->assertSessionHas('error');

        $this->assertSame(1, $this->row()->quantity);
        $this->assertTrue($this->row()->hasPricedOption());
        $this->assertEqualsWithDelta(60, Basket::getBasket()->total(), 0.001);
    }

    public function test_a_paid_option_cannot_be_added_to_several_units(): void
    {
        $this->configure([]);
        $this->changeQuantity('plus')->assertSessionMissing('error');

        $this->configure(['extra_ram' => 'yes'])->assertSessionHas('error');
        $this->assertSame(2, $this->row()->quantity);
        $this->assertSame([], $this->row()->getOptions());

        $this->changeQuantity('minus');
        $this->configure(['extra_ram' => 'yes'])->assertSessionMissing('error');
        $this->assertTrue($this->row()->hasPricedOption());
    }

    public function test_a_free_option_is_kept_when_the_quantity_changes(): void
    {
        $this->configure(['nickname' => 'box']);

        $this->changeQuantity('plus')->assertSessionMissing('error');

        $this->assertSame(2, $this->row()->quantity);
        $this->assertSame('box', $this->row()->getOptions()[0]->value);
        $this->assertTrue(Basket::getBasket()->checkValid());
    }

    public function test_a_basket_with_several_units_and_a_paid_option_goes_back_to_one_unit_before_the_order(): void
    {
        $this->configure(['extra_ram' => 'yes']);
        BasketRow::whereKey($this->row()->id)->toBase()->update(['quantity' => 3]);

        $this->get(route('front.store.basket.checkout'))->assertSessionHas('warning', __('store.basket.options_single_unit'));
        $this->assertSame(1, $this->row()->quantity);
        $this->assertTrue($this->row()->hasPricedOption());
        $this->assertTrue(Basket::getBasket()->checkValid());
    }
}
