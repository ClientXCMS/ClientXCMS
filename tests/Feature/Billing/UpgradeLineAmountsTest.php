<?php

namespace Tests\Feature\Billing;

use App\Core\Environment\RuntimeEnvironment;
use App\DTO\Store\UpgradeDTO;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpgradeLineAmountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeTaxMode(TaxesService::MODE_TAX_EXCLUDED);
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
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
        [$service, $product] = $this->serviceToUpgrade('FR', 'weekly', Carbon::now()->addDays(5), 10, 80, 10);

        $this->actingAs($service->customer)
            ->get(route('front.services.upgrade_process', ['service' => $service, 'product' => $product]))
            ->assertRedirect();

        $invoice = Invoice::where('customer_id', $service->customer_id)->firstOrFail();
        $this->assertUpgradeLine($invoice, 50, 60, 10, 12, 20);
        $this->assertHeader($invoice, 60, 12, 10, 72);
    }

    #[DataProvider('weeklyDaysLeft')]
    public function test_a_weekly_upgrade_near_its_end_charges_the_new_price_once(int $daysLeft, float $prorata): void
    {
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade('DE', 'weekly', Carbon::now()->addDays($daysLeft), 10, 80, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertEqualsWithDelta(80, (float) $invoice->items()->where('type', 'renewal')->sole()->unit_price_ht, 0.001);
        $this->assertUpgradeLine($invoice, $prorata, $prorata * 1.19, 10, 11.9, 19);
        $this->assertHeader($invoice, 90 + $prorata, (90 + $prorata) * 0.19, 10, (90 + $prorata) * 1.19);
    }

    public static function weeklyDaysLeft(): array
    {
        return ['three days' => [3, 30], 'one day' => [1, 10], 'last hours' => [0, 0]];
    }

    public function test_a_weekly_service_paid_two_weeks_ahead_pays_the_difference_on_every_week_left(): void
    {
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade('DE', 'weekly', Carbon::now()->addDays(14), 10, 80, 0);

        $this->assertUpgradeLine($this->upgradeAsStaff($service, $product), 140, 166.6, 0, 0, 19);
    }

    public function test_a_weekly_upgrade_to_a_cheaper_product_charges_its_setup_fees_only(): void
    {
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade('FR', 'weekly', Carbon::now()->addDays(5), 10, 4, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, 0, 0, 10, 12, 20);
        $this->assertHeader($invoice, 10, 2, 10, 12);
    }

    public function test_a_one_time_upgrade_drops_its_setup_fees_when_the_store_turns_them_off(): void
    {
        Setting::updateSettings(['add_setupfee_on_upgrade' => 'false']);
        [$service, $product] = $this->serviceToUpgrade('DE', 'onetime', null, 10, 100, 10);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, 100, 119, 0, 0, 19);
        $this->assertHeader($invoice, 100, 19, 0, 119);
        $this->assertFirstPaymentAnnounced(100, $service, $product);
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
        $this->assertSame(__('client.services.upgrade.upgrade_to2', ['product' => $product->name]), $invoice->items()->sole()->name);
    }

    #[DataProvider('pricesOfAServiceWithoutEndDate')]
    public function test_a_recurring_service_without_an_end_date_is_charged_the_price_announced(array $prices, float $price, float $setup): void
    {
        $service = $this->serviceWithoutEndDate();
        $product = $this->createProductModel('active', 1, ['monthly' => 100, 'setup_monthly' => 10] + $prices);
        $this->assertFirstPaymentAnnounced($price + $setup, $service, $product);

        $invoice = $this->upgradeAsStaff($service, $product);

        $this->assertUpgradeLine($invoice, $price, $price * 1.19, $setup, $setup * 1.19, 19);
        $this->assertSame(__('client.services.upgrade.upgrade_to2', ['product' => $product->name]), $invoice->items()->sole()->name);
        $this->assertHeader($invoice, $price + $setup, ($price + $setup) * 0.19, $setup, ($price + $setup) * 1.19);
    }

    public static function pricesOfAServiceWithoutEndDate(): array
    {
        return [
            'sold once' => [['onetime' => 500, 'setup_onetime' => 50], 500, 50],
            'sold by month only' => [[], 100, 10],
        ];
    }

    public function test_the_customer_of_a_service_without_an_end_date_gets_the_invoice_of_its_upgrade(): void
    {
        $service = $this->serviceWithoutEndDate();
        $product = $this->createProductModel('active', 1, ['monthly' => 100]);

        $response = $this->actingAs($service->customer)->get(route('front.services.upgrade_process', ['service' => $service, 'product' => $product]));

        $response->assertRedirect(route('front.invoices.show', ['invoice' => Invoice::where('customer_id', $service->customer_id)->sole()->id]));
        $this->assertSame(1, Upgrade::count());
    }

    public function test_an_upgrade_that_fails_leaves_no_invoice_no_upgrade_and_no_renewal(): void
    {
        [$service, $product] = $this->serviceToUpgrade('DE', 'monthly', Carbon::now()->addDay(), 10, 100, 10);
        $written = fn () => [Invoice::count(), Upgrade::count(), ServiceRenewals::count(), InvoiceItem::count()];
        $before = $written();
        InvoiceItem::creating(fn (InvoiceItem $line) => $line->type === 'upgrade' ? throw new \RuntimeException('Refused line') : null);

        $this->assertSame('Refused line', rescue(fn () => InvoiceService::createInvoiceFromUpgrade($service, $product), fn (\Throwable $e) => $e->getMessage(), false));

        $this->assertSame($before, $written());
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

        // 10 a week against 100 a month: the month of the current product costs 52 weeks out of 12.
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

    private function serviceWithoutEndDate(): Service
    {
        [$service] = $this->serviceToUpgrade('DE', 'monthly', null, 10, 20, 0);

        return $service->fresh();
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
