<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Coupon;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A coupon limited to some products must not discount the renewals of the others.
 */
class CouponProductScopeTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $small;

    private Product $big;

    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'add_setupfee_on_upgrade' => 'false']);
        $this->small = $this->createProductModel('active', 10, ['monthly' => 10]);
        $this->big = $this->createProductModel('active', 10, ['monthly' => 100]);
        $this->coupon = $this->createCoupon(['type' => 'percent', 'is_global' => false, 'applied_month' => Coupon::APPLIED_MONTH_UNLIMITED], ['monthly' => 50]);
        $this->coupon->products()->attach($this->small->id);
        PricingService::forgot();
        $this->customer = $this->createCustomerModel();
    }

    /** @return array<int, Service> the services ordered with the coupon, by product */
    private function orderWithCoupon(Product ...$products): array
    {
        $basket = $this->createBasketForCustomer($this->customer);
        foreach ($products as $product) {
            $basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);
        }
        $basket->update(['coupon_id' => $this->coupon->id]);
        InvoiceService::createInvoiceFromBasket(Basket::find($basket->id), $this->createGatewayModel())->complete(false);
        $this->artisan('invoices:delivery')->run();

        return Service::where('customer_id', $this->customer->id)->get()->keyBy('product_id')->all();
    }

    private function renewalTotal(Service $service): float
    {
        return (float) ServiceService::createRenewalInvoice(Service::find($service->id), 'monthly')->total;
    }

    public function test_a_product_ordered_next_to_a_discounted_one_renews_at_its_full_price(): void
    {
        $services = $this->orderWithCoupon($this->small, $this->big);

        $this->assertEqualsWithDelta(5, $this->renewalTotal($services[$this->small->id]), 0.001);
        $this->assertEqualsWithDelta(100, $this->renewalTotal($services[$this->big->id]), 0.001);
        $this->assertNull($services[$this->big->id]->getMetadata('coupon_id'));
    }

    public function test_a_coupon_does_not_follow_a_service_upgraded_to_a_product_it_does_not_cover(): void
    {
        $service = $this->orderWithCoupon($this->small)[$this->small->id];
        InvoiceService::createInvoiceFromUpgrade($service, $this->big)->complete();
        $this->artisan('invoices:delivery')->run();
        $this->assertSame($this->big->id, $service->fresh()->product_id);

        $this->assertEqualsWithDelta(100, $this->renewalTotal($service), 0.001);
    }

    public function test_a_coupon_without_product_list_follows_the_service(): void
    {
        $this->coupon->products()->detach();
        $service = $this->orderWithCoupon($this->small)[$this->small->id];
        $service->update(['product_id' => $this->big->id]);

        $this->assertEqualsWithDelta(50, $this->renewalTotal($service), 0.001);
    }
}
