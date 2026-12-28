<?php

namespace Tests\Feature\Billing;

use App\DTO\Store\UpgradeDTO;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class UpgradeLineAmountsTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeTaxMode(TaxesService::MODE_TAX_EXCLUDED);
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_a_prorated_upgrade_carries_its_setup_fees_apart_from_its_price(): void
    {
        // The prorata also reads the system clock: frozen at the present, both clocks agree on 45 days left, charged over a 30-day month.
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade('DE', 'monthly', Carbon::now()->addDays(45), 10, 100, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, 135, 160.65, 10, 11.9, 19);
        $this->assertHeader($invoice, 145, 27.55, 10, 172.55);
    }

    public function test_a_prorated_upgrade_drops_its_setup_fees_when_the_store_turns_them_off(): void
    {
        $this->freezeSecond();
        Setting::updateSettings(['add_setupfee_on_upgrade' => 'false']);
        [$service, $product] = $this->serviceToUpgrade('DE', 'monthly', Carbon::now()->addDays(45), 10, 100, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, 135, 160.65, 0, 0, 19);
        $this->assertHeader($invoice, 135, 25.65, 0, 160.65);
    }

    public function test_a_one_time_upgrade_charges_its_setup_fees_once(): void
    {
        [$service, $product] = $this->serviceToUpgrade('DE', 'onetime', null, 10, 100, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, 100, 119, 10, 11.9, 19);
        $this->assertHeader($invoice, 110, 20.9, 10, 130.9);
        $this->assertFirstPaymentAnnounced(110, $service, $product);
    }

    public function test_a_weekly_upgrade_ordered_by_its_customer_is_charged_for_the_days_left(): void
    {
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade('FR', 'weekly', Carbon::now()->addDays(5), 10, 100, 10);

        $this->actingAs($service->customer)
            ->get(route('front.services.upgrade_process', ['service' => $service, 'product' => $product]))
            ->assertRedirect();

        $invoice = Invoice::where('customer_id', $service->customer_id)->firstOrFail();
        $this->assertUpgradeLine($invoice, 64.29, 77.15, 10, 12, 20, 0.005);
        $this->assertHeader($invoice, 74.29, 14.86, 10, 89.15);
    }

    // The difference between the two weekly prices, spread over seven days.
    #[DataProvider('weeklyUpgrades')]
    public function test_a_weekly_upgrade_is_charged_for_the_days_left(int $daysLeft, float $newPrice, float $line, ?float $renewal, float $total): void
    {
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade('FR', 'weekly', Carbon::now()->addDays($daysLeft), 10, $newPrice, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, $line, $line * 1.2, 10, 12, 20, 0.005);
        $renewals = $invoice->items()->where('type', 'renewal')->pluck('unit_price_ht')->map(fn ($price) => (float) $price)->all();
        $this->assertSame($renewal === null ? [] : [$renewal], $renewals);
        $this->assertEqualsWithDelta($total, (float) $invoice->fresh()->total, 0.001);
    }

    public static function weeklyUpgrades(): array
    {
        return [
            '5 days left' => [5, 100, 64.29, null, 89.15],
            '2 days left, renewed for the next week' => [2, 100, 25.71, 100.0, 162.85],
            'extended to 12 days' => [12, 100, 154.29, null, 197.15],
            'last day, renewed for the next week' => [0, 100, 0, 100.0, 132],
            'cheaper product' => [5, 4, 0, null, 12],
            'cheaper product, renewed for the next week' => [2, 4, 0, 4.0, 16.8],
        ];
    }

    #[DataProvider('upgradesWithoutSetupFees')]
    public function test_an_upgrade_drops_its_setup_fees_when_the_store_turns_them_off(string $billing, ?int $daysLeft, float $price, float $total): void
    {
        $this->freezeSecond();
        Setting::updateSettings(['add_setupfee_on_upgrade' => 'false']);
        [$service, $product] = $this->serviceToUpgrade('DE', $billing, $daysLeft === null ? null : Carbon::now()->addDays($daysLeft), 10, 100, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, $price, $price * 1.19, 0, 0, 19, 0.005);
        $this->assertHeader($invoice, $price, $total - $price, 0, $total);
        $this->assertFirstPaymentAnnounced($price, $service, $product);
    }

    public static function upgradesWithoutSetupFees(): array
    {
        return ['one-time' => ['onetime', null, 100, 119], 'weekly' => ['weekly', 5, 64.29, 76.51]];
    }

    public function test_an_upgrade_to_a_product_without_setup_fees_is_taxed_at_the_rate_of_its_customer(): void
    {
        [$service, $product] = $this->serviceToUpgrade('DE', 'onetime', null, 10, 100, 0);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, 100, 119, 0, 0, 19);
        $this->assertHeader($invoice, 100, 19, 0, 119);
    }

    public function test_a_one_time_service_with_an_end_date_is_still_charged_the_whole_price(): void
    {
        [$service, $product] = $this->serviceToUpgrade('DE', 'onetime', null, 10, 100, 10);
        // Set after the switch to one-time billing, which clears it: the end date stays on the service.
        $service->expires_at = Carbon::now()->addDays(20);
        $service->save();
        $this->assertNotNull($service->fresh()->expires_at);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, 100, 119, 10, 11.9, 19);
        $this->assertHeader($invoice, 110, 20.9, 10, 130.9);
    }

    public function test_a_recurring_service_without_an_end_date_is_announced_at_the_one_time_price(): void
    {
        $customer = Customer::factory()->create(['country' => 'DE']);
        $current = $this->createProductModel('active', 1, ['monthly' => 10]);
        $product = $this->createProductModel('active', 1, ['monthly' => 100, 'setup_monthly' => 10, 'onetime' => 500, 'setup_onetime' => 50]);
        $service = $this->createServiceModel($customer->id, 'active', ['monthly' => 10]);
        $service->product_id = $current->id;
        $service->billing = 'monthly';
        $service->expires_at = null;
        $service->save();

        $price = rescue(fn () => (new UpgradeDTO($service->fresh()))->generatePrice($product), null, false);

        $this->assertNotNull($price);
        $this->assertEqualsWithDelta(500, $price->priceHT(), 0.001);
        $this->assertEqualsWithDelta(550, $price->firstPaymentHT(), 0.001);
    }

    public function test_a_one_time_upgrade_in_a_tax_included_store_is_split_at_the_rate_of_its_customer(): void
    {
        $this->storeTaxMode(TaxesService::MODE_TAX_INCLUDED);
        [$service, $product] = $this->serviceToUpgrade('DE', 'onetime', null, 9.99, 119.99, 7.77);
        auth('web')->setUser(Customer::factory()->create(['country' => 'LU']));

        $invoice = $this->upgradeAsStaff($service, $product);

        // The line is taxed from its rounded tax-exclusive amounts: within half a cent of the prices entered here.
        $this->assertUpgradeLine($invoice, 100.83, 119.99, 6.53, 7.77, 19, 0.005);
        $this->assertHeader($invoice, 107.36, 20.4, 6.53, 127.76);
    }

    public function test_a_weekly_upgrade_to_a_product_without_a_weekly_price_stays_prorated(): void
    {
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade('DE', 'weekly', Carbon::now()->addDays(5), 10, 100, 10, 'monthly');

        $invoice = $this->upgradeAsStaff($service, $product);

        // 100 a month against 10 a week, which is 52 weeks out of 12 months.
        $prorata = round(5 / (int) Carbon::now()->format('t') * (100 - 10 * 52 / 12), 2);
        $this->assertUpgradeLine($invoice, $prorata, $prorata * 1.19, 10, 11.9, 19);
    }

    private function storeTaxMode(string $mode): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', $mode);
        $settings->save();
    }

    private function serviceToUpgrade(string $country, string $billing, ?Carbon $expiresAt, float $currentPrice, float $newPrice, float $newSetup, ?string $newBilling = null): array
    {
        $customer = Customer::factory()->create(['country' => $country]);
        $current = $this->createProductModel('active', 1, [$billing => $currentPrice]);
        // Another period, at another price: the line follows the billing period of the service.
        $newBilling ??= $billing;
        $new = $this->createProductModel('active', 1, [$newBilling => $newPrice, 'setup_'.$newBilling => $newSetup, 'annually' => 999, 'setup_annually' => 99]);
        $service = $this->createServiceModel($customer->id, 'active', [$billing => $currentPrice]);
        $service->product_id = $current->id;
        $service->billing = $billing;
        $service->expires_at = $expiresAt;
        $service->save();

        return [$service, $new];
    }

    private function upgradeAsStaff(Service $service, Product $product): Invoice
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::firstOrFail();
        $admin->role->update(['is_admin' => true]);
        auth('admin')->setUser($admin);

        $this->post(route('admin.services.upgrade', ['service' => $service->id]), ['product_id' => $product->id, 'type' => 'invoice'])
            ->assertRedirect();

        return Invoice::where('customer_id', $service->customer_id)->firstOrFail();
    }

    private function assertUpgradeLine(Invoice $invoice, float $priceHt, float $priceTtc, float $setupHt, float $setupTtc, float $vatRate, float $ttcDelta = 0.001): void
    {
        /** @var InvoiceItem $line */
        $line = $invoice->items()->where('type', 'upgrade')->firstOrFail();
        $this->assertEqualsWithDelta($priceHt, (float) $line->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta($priceTtc, (float) $line->unit_price_ttc, $ttcDelta);
        $this->assertEqualsWithDelta($setupHt, (float) $line->unit_setup_ht, 0.001);
        $this->assertEqualsWithDelta($setupTtc, (float) $line->unit_setup_ttc, $ttcDelta);
        $this->assertEqualsWithDelta($vatRate, (float) $line->vat_rate, 0.0001);
    }

    // Staff choose the product on this amount: it is the subtotal of the invoice.
    private function assertFirstPaymentAnnounced(float $expected, Service $service, Product $product): void
    {
        $this->assertEqualsWithDelta($expected, (new UpgradeDTO($service->fresh()))->generatePrice($product)->firstPaymentHT(), 0.001);
    }

    private function assertHeader(Invoice $invoice, float $subtotal, float $tax, float $setupfees, float $total): void
    {
        $invoice->refresh();
        $this->assertEqualsWithDelta($subtotal, (float) $invoice->subtotal, 0.001);
        $this->assertEqualsWithDelta($tax, (float) $invoice->tax, 0.001);
        $this->assertEqualsWithDelta($setupfees, (float) $invoice->setupfees, 0.001);
        $this->assertEqualsWithDelta($total, (float) $invoice->total, 0.001);
    }
}
