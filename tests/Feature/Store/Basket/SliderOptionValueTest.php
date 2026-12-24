<?php

namespace Tests\Feature\Store\Basket;

use App\DTO\Store\ConfigOptionDTO;
use App\Models\Billing\ConfigOption;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A slider only gives the values the browser offers: a value between two steps was billed for the lower one and
 * delivered in full, a negative one took money off.
 */
class SliderOptionValueTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private ConfigOption $option;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = $this->createCustomerModel();
        $this->createBasketForCustomer($customer);
        $this->product = $this->createProductModel('active', 10, ['monthly' => 10]);
        $this->option = $this->createOptionModel(ConfigOption::TYPE_SLIDER, 'additional_memory', ['monthly' => 3]);
        $this->option->products()->save($this->product);
        PricingService::forgot();
        $this->actingAs($customer);
    }

    private function isAccepted(array $attributes, string $value): bool
    {
        $this->option->update($attributes);
        BasketRow::query()->delete();
        $this->app['session']->forget('error');
        $response = $this->post(route('front.store.basket.config', ['product' => $this->product]), ['billing' => 'monthly', 'currency' => 'USD', 'options' => ['additional_memory' => $value]]);
        $error = session('error');
        $this->assertSame($error === null ? 1 : 0, BasketRow::count(), $response->getStatusCode().' '.$error);

        return $error === null;
    }

    public function test_a_value_between_two_steps_is_refused(): void
    {
        $this->assertFalse($this->isAccepted([], '0.99'));
        $this->assertTrue($this->isAccepted([], '4'));
        $this->assertFalse($this->isAccepted(['step' => 5], '4'));
        $this->assertTrue($this->isAccepted(['step' => 5], '15'));
        // The steps start at the minimum, as in the browser.
        $this->assertTrue($this->isAccepted(['min_value' => 2, 'step' => 5], '7'));
        $this->assertFalse($this->isAccepted(['min_value' => 2, 'step' => 5], '5'));
    }

    public function test_a_negative_value_is_refused_without_a_minimum(): void
    {
        $this->assertFalse($this->isAccepted(['min_value' => null], '-3'));
        $this->assertTrue($this->isAccepted(['min_value' => null], '3'));
        $this->assertTrue($this->isAccepted(['min_value' => -5], '-3'), 'staff may choose a negative minimum');
        // Without a minimum, the browser counts from the value first shown.
        $this->assertTrue($this->isAccepted(['min_value' => null, 'step' => 10, 'default_value' => '5'], '25'));
    }

    public function test_a_value_stored_between_two_steps_is_billed_for_the_higher_one(): void
    {
        $this->assertSame(1, (new ConfigOptionDTO($this->option, '0.99'))->quantity());
        $this->assertSame(4, (new ConfigOptionDTO($this->option, '4'))->quantity());
        $this->assertSame(0, (new ConfigOptionDTO($this->option, null))->quantity());
    }
}
