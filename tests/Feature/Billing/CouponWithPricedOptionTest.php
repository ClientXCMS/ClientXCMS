<?php

namespace Tests\Feature\Billing;

use App\Models\Admin\Setting;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Services\Billing\InvoiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A coupon discounts the product, not its options: the discount written on the invoice line must be the one
 * the customer really got, because the total is computed again from it.
 */
class CouponWithPricedOptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'proforma', 'allow_add_balance_to_invoices' => true]);
    }

    private function basket(float $price, array $optionPrices, array $coupon, string $billing = 'monthly'): Basket
    {
        $customer = $this->createCustomerModel();
        $customer->markEmailAsVerified();
        $customer->update(['balance' => 100]);
        $product = $this->createProductModel('active', 10, [$billing => $price]);
        $this->createOptionModel(ConfigOption::TYPE_TEXT, 'extra_ram', $optionPrices)->products()->save($product);
        PricingService::forgot();
        $basket = $this->createBasketForCustomer($customer);
        $basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => $billing, 'currency' => 'USD', 'options' => json_encode(['extra_ram' => 'yes'])]);
        $basket->update(['coupon_id' => $this->createCoupon(['is_global' => true, 'type' => 'percent'], $coupon)->id]);

        return Basket::find($basket->id);
    }

    private function invoice(Basket $basket): Invoice
    {
        return InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());
    }

    public function test_the_price_of_an_option_is_not_part_of_the_discount(): void
    {
        $basket = $this->basket(10, ['monthly' => 50], ['monthly' => 5]);
        $this->assertEqualsWithDelta(0.5, $basket->discount(), 0.001, 'the basket shows the discount of the invoice');
        $invoice = $this->invoice($basket);
        $this->assertEqualsWithDelta(59.5, (float) $invoice->total, 0.001);
        $this->assertEqualsWithDelta(0.5, (float) $invoice->items()->where('type', 'service')->first()->discountTotal(), 0.001);

        // An instalment recalculates the invoice: the option must still be there.
        $this->actingAs($invoice->customer)->post(route('front.invoices.balance', ['invoice' => $invoice]), ['amount' => '0.01'])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(59.49, (float) $invoice->fresh()->total, 0.001);
    }

    public function test_the_discount_of_a_one_time_product_and_its_setup_fees_leaves_the_option_out(): void
    {
        $basket = $this->basket(100, ['onetime' => 50, 'setup_onetime' => 20], ['onetime' => 10, 'setup_onetime' => 10], 'onetime');

        $this->assertEqualsWithDelta(10, $basket->discount(BasketRow::PRICE), 0.001);
        $this->assertEqualsWithDelta(0, $basket->discount(BasketRow::SETUP_FEES), 0.001);
        $this->assertEqualsWithDelta(10, (float) $this->invoice($basket)->items()->where('type', 'service')->first()->discountTotal(), 0.001);
    }

    public function test_a_discount_of_a_thousand_or_more_is_counted_in_full(): void
    {
        $invoice = $this->invoice($this->basket(4000, ['monthly' => 50], ['monthly' => 50]));
        $this->assertEqualsWithDelta(2050, (float) $invoice->total, 0.001);

        $invoice->recalculate();

        $this->assertEqualsWithDelta(2050, (float) $invoice->fresh()->total, 0.001);
    }

    public function test_a_discount_stored_with_a_thousands_separator_is_still_read(): void
    {
        $item = new InvoiceItem;
        $item->discount = ['value_price' => 50, 'type' => 'percent', 'code' => 'OLD', 'sub_price' => '2,000.00', 'sub_setup' => '1.50'];

        $this->assertEqualsWithDelta(2001.5, $item->discountTotal(), 0.001);
    }
}
