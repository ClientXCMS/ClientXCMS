<?php

namespace Tests\Feature\Security;

use App\DTO\Store\UpgradeDTO;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Store\PricingService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The upgrade prorata must be computed on the whole time left on the service:
 * the year component of the remaining interval used to be ignored, so a
 * service with more than a year left was upgraded for a fraction of the price.
 */
class UpgradeProrataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Admin\Setting::updateSettings([
            'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'store_vat_enabled' => true,
            'minimum_days_to_force_renewal_with_upgrade' => 3,
            'add_setupfee_on_upgrade' => 'false',
            'store_currency' => 'USD',
        ]);
    }

    private function service(string $billing, int $oldPrice, Carbon $expiresAt): Service
    {
        $customer = $this->createCustomerModel();
        $oldProduct = $this->createProductModel('active', 1, [$billing => $oldPrice]);
        $service = new Service;
        $service->name = 'Svc';
        $service->type = 'none';
        $service->currency = 'USD';
        $service->status = 'active';
        $service->billing = $billing;
        $service->product_id = $oldProduct->id;
        $service->customer_id = $customer->id;
        $service->expires_at = $expiresAt;
        $service->save();
        $this->createPriceModel($service->id, 'USD', [$billing => $oldPrice], 'service');
        PricingService::forgot();

        return $service;
    }

    private function remainingDays(Service $service): int
    {
        return (int) floor(Carbon::now()->diffInDays($service->expires_at, false));
    }

    public function test_full_years_left_are_charged(): void
    {
        $service = $this->service('annually', 100, now()->addYear()->addDays(20));
        $newProduct = $this->createProductModel('active', 1, ['annually' => 200]);

        $firstPayment = (new UpgradeDTO($service))->generatePrice($newProduct)->firstPaymentHT();

        // More than a year left on a 100/year difference: more than 100, about 13 months of it.
        $expected = round($this->remainingDays($service) / 30 * (100 / 12), 2);
        $this->assertGreaterThan(100, $firstPayment);
        $this->assertEqualsWithDelta($expected, $firstPayment, 0.01);
    }

    public function test_no_forced_renewal_when_more_than_a_year_left(): void
    {
        // 1 year and 2 days: the day component is below the threshold, the time left is not.
        $service = $this->service('annually', 100, now()->addYear()->addDays(2));
        $newProduct = $this->createProductModel('active', 1, ['annually' => 200]);

        $this->assertFalse(UpgradeDTO::mustForceRenewal($service));
        $firstPayment = (new UpgradeDTO($service))->generatePrice($newProduct)->firstPaymentHT();
        $this->assertEqualsWithDelta(round($this->remainingDays($service) / 30 * (100 / 12), 2), $firstPayment, 0.01);
    }

    public function test_less_than_a_month_left_is_priced_as_before(): void
    {
        $service = $this->service('monthly', 10, now()->addDays(15));
        $newProduct = $this->createProductModel('active', 1, ['monthly' => 20]);

        $now = new \DateTime;
        $expected = round($now->diff($service->expires_at)->d / (int) $now->format('t') * 10, 2);

        $this->assertEqualsWithDelta($expected, (new UpgradeDTO($service))->generatePrice($newProduct)->firstPaymentHT(), 0.01);
        $this->assertFalse(UpgradeDTO::mustForceRenewal($service));
    }

    public function test_monthly_service_with_months_left_is_priced_as_before(): void
    {
        $service = $this->service('monthly', 10, now()->addMonths(2)->addDays(10));
        $newProduct = $this->createProductModel('active', 1, ['monthly' => 20]);

        $expected = round($this->remainingDays($service) / 30 * 10, 2);

        $this->assertEqualsWithDelta($expected, (new UpgradeDTO($service))->generatePrice($newProduct)->firstPaymentHT(), 0.01);
    }

    public function test_few_days_left_still_forces_renewal(): void
    {
        $service = $this->service('monthly', 10, now()->addDays(2));
        $newProduct = $this->createProductModel('active', 1, ['monthly' => 20]);

        $this->assertTrue(UpgradeDTO::mustForceRenewal($service));
        $now = new \DateTime;
        $prorata = round($now->diff($service->expires_at)->d / (int) $now->format('t') * 10, 2);
        // The next period is charged once, by the renewal line of the upgrade invoice.
        $this->assertEqualsWithDelta($prorata, (new UpgradeDTO($service))->generatePrice($newProduct)->firstPaymentHT(), 0.01);

        $invoice = InvoiceService::createInvoiceFromUpgrade($service, $newProduct);
        $this->assertSame(1, $invoice->items()->where('type', 'renewal')->count());
        $this->assertEqualsWithDelta($prorata + 20, (float) $invoice->fresh()->subtotal, 0.01);
    }

    public function test_upgrading_an_expired_active_service_charges_the_new_period_once(): void
    {
        $service = $this->service('monthly', 10, now()->subDays(2));
        $newProduct = $this->createProductModel('active', 1, ['monthly' => 20]);

        $this->assertTrue(UpgradeDTO::mustForceRenewal($service));
        $invoice = InvoiceService::createInvoiceFromUpgrade($service, $newProduct)->fresh();

        // One renewal line at the new price, nothing left to prorate: one period of 20.
        $this->assertSame(1, $invoice->items()->where('type', 'renewal')->count());
        $this->assertEqualsWithDelta(0, (float) $invoice->items()->where('type', 'upgrade')->value('unit_price_ht'), 0.01);
        $this->assertEqualsWithDelta(20, (float) $invoice->subtotal, 0.01);
    }
}
