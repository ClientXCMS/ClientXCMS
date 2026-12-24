<?php

namespace Tests\Feature\Billing;

use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnpricedOptionOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_option_without_any_price_adds_nothing_and_takes_nothing_off(): void
    {
        \App\Models\Admin\Setting::updateSettings(['store_vat_enabled' => false]);
        $customer = $this->createCustomerModel();
        $basket = $this->createBasketForCustomer($customer);
        $product = $this->createProductModel('active', 10, ['monthly' => 100]);
        $this->createOptionModel('text', 'nickname', [])->products()->save($product);
        $this->createOptionModel('slider', 'slots', [])->products()->save($product);
        PricingService::forgot();
        $basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD', 'options' => json_encode(['nickname' => 'box', 'slots' => '50'])]);

        $basket = Basket::find($basket->id);
        $this->assertEqualsWithDelta(100, $basket->total(), 0.001);
        $invoice = InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());

        $this->assertEqualsWithDelta(100, (float) $invoice->total, 0.001);
        $this->assertEquals([0, 0], $invoice->items()->where('type', 'config_option')->pluck('unit_price_ht')->all());
    }
}
