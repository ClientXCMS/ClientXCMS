<?php

namespace Tests\Feature\Billing;

use App\Models\Admin\Setting;
use App\Models\Provisioning\Service;
use App\Models\Store\Coupon;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staff can renew a service for another duration than its own: the discount is the one of the billed duration.
 */
class RenewalDiscountCycleTest extends TestCase
{
    use RefreshDatabase;

    private function service(array $couponPrices): Service
    {
        Setting::updateSettings(['store_vat_enabled' => false]);
        $product = $this->createProductModel('active', 10, ['monthly' => 10, 'annually' => 100]);
        $coupon = $this->createCoupon(['type' => 'percent', 'is_global' => true, 'applied_month' => Coupon::APPLIED_MONTH_UNLIMITED], $couponPrices);
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'active', []);
        $service->update(['product_id' => $product->id, 'billing' => 'monthly']);
        $service->attachMetadata('coupon_id', $coupon->id);
        PricingService::forgot();

        return Service::find($service->id);
    }

    private function staffRenewalTotal(Service $service, string $billing): float
    {
        $this->performAdminAction('POST', route('admin.services.renew', ['service' => $service]), ['billing' => $billing, 'invoice_id' => 'none'])->assertRedirect();

        return (float) $service->fresh()->invoice->total;
    }

    public function test_a_year_is_billed_at_the_discounted_price_of_a_year(): void
    {
        $this->assertEqualsWithDelta(80, $this->staffRenewalTotal($this->service(['monthly' => 50, 'annually' => 20]), 'annually'), 0.001);
    }

    public function test_the_own_duration_of_the_service_keeps_its_discount(): void
    {
        $this->assertEqualsWithDelta(5, $this->staffRenewalTotal($this->service(['monthly' => 50, 'annually' => 20]), 'monthly'), 0.001);
    }

    public function test_a_coupon_that_does_not_discount_the_billed_duration_leaves_its_full_price(): void
    {
        $this->assertEqualsWithDelta(100, $this->staffRenewalTotal($this->service(['monthly' => 50]), 'annually'), 0.001);
    }
}
