<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\Coupon;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CouponRenewalTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('couponsCoveringTheWholePrice')]
    public function test_a_coupon_covering_the_whole_price_renews_at_zero(string $type, float $value): void
    {
        $service = $this->serviceWithCoupon(['monthly' => 100], $type, ['monthly' => $value]);

        $invoice = InvoiceService::createInvoiceFromService($service);

        $this->assertRenewalPrice(0, $invoice);
        $this->assertEqualsWithDelta(0, (float) $invoice->fresh()->total, 0.001);
    }

    public static function couponsCoveringTheWholePrice(): array
    {
        return [
            'full percentage' => [Coupon::TYPE_PERCENT, 100],
            'fixed amount above the price' => [Coupon::TYPE_FIXED, 150],
        ];
    }

    public function test_the_discount_is_computed_on_the_invoiced_period(): void
    {
        $service = $this->serviceWithCoupon(['monthly' => 100, 'annually' => 1000], Coupon::TYPE_PERCENT, ['monthly' => 10, 'annually' => 20]);

        $this->assertRenewalPrice(800, InvoiceService::createInvoiceFromService($service, 'annually'));
    }

    #[DataProvider('couponDurations')]
    public function test_a_coupon_reserved_for_the_invoiced_period_applies(int $appliedMonth): void
    {
        $service = $this->serviceWithCoupon(['monthly' => 100, 'annually' => 1000], Coupon::TYPE_PERCENT, ['annually' => 20], $appliedMonth);

        $this->assertRenewalPrice(800, InvoiceService::createInvoiceFromService($service, 'annually'));
    }

    public static function couponDurations(): array
    {
        return [
            'unlimited' => [Coupon::APPLIED_MONTH_UNLIMITED],
            'three renewals' => [3],
        ];
    }

    public function test_a_coupon_without_a_discount_on_the_invoiced_period_leaves_the_full_price(): void
    {
        $service = $this->serviceWithCoupon(['monthly' => 100, 'annually' => 1000], Coupon::TYPE_PERCENT, ['monthly' => 10]);

        $this->assertRenewalPrice(1000, InvoiceService::createInvoiceFromService($service, 'annually'));
    }

    public function test_a_coupon_that_no_longer_applies_leaves_the_full_price(): void
    {
        $service = $this->serviceWithCoupon(['monthly' => 100], Coupon::TYPE_PERCENT, ['monthly' => 100], Coupon::APPLIED_MONTH_FIRST);
        $service->forceFill(['renewals' => 1])->save();

        $this->assertRenewalPrice(100, InvoiceService::createInvoiceFromService($service));
    }

    private function serviceWithCoupon(array $prices, string $type, array $discounts, int $appliedMonth = Coupon::APPLIED_MONTH_UNLIMITED): Service
    {
        $coupon = $this->createCouponModel($type, $discounts);
        $coupon->forceFill(['applied_month' => $appliedMonth])->save();
        $service = $this->createServiceModel(Customer::factory()->create()->id, 'active', $prices)->refresh();
        $service->attachMetadata('coupon_id', $coupon->id);

        return $service;
    }

    private function assertRenewalPrice(float $expected, Invoice $invoice): void
    {
        $line = $invoice->items()->where('type', 'renewal')->firstOrFail();
        $this->assertEqualsWithDelta($expected, (float) $line->unit_price_ht, 0.001);
    }
}
