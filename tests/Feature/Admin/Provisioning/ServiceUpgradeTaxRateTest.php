<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class ServiceUpgradeTaxRateTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeTaxMode(TaxesService::MODE_TAX_EXCLUDED);
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        $this->customer = Customer::factory()->create(['country' => 'DE']);
    }

    public function test_an_upgrade_invoiced_by_staff_ignores_the_customer_logged_in_the_same_browser(): void
    {
        [$service, $product] = $this->serviceToUpgrade(['monthly' => 10], ['monthly' => 100, 'setup_monthly' => 10]);
        $browsing = Customer::factory()->create(['country' => 'LU']);

        $invoice = $this->upgradeAsStaff($service, $product, $browsing);

        $this->assertTrue(auth('web')->user()->is($browsing));
        $this->assertUpgradeLineAtGermanRate($invoice);
    }

    public function test_an_upgrade_invoiced_by_staff_alone_is_taxed_for_the_customer_of_the_service(): void
    {
        [$service, $product] = $this->serviceToUpgrade(['monthly' => 10], ['monthly' => 100, 'setup_monthly' => 10]);

        $invoice = $this->upgradeAsStaff($service, $product, null);

        $this->assertUpgradeLineAtGermanRate($invoice);
    }

    public function test_an_upgrade_invoiced_by_staff_in_a_tax_included_store_is_split_at_the_rate_of_the_customer(): void
    {
        $this->storeTaxMode(TaxesService::MODE_TAX_INCLUDED);
        // The prorata also reads the system clock: frozen at the present, both clocks agree on 45 days left, charged over a 30-day month.
        $this->freezeSecond();
        [$service, $product] = $this->serviceToUpgrade(['monthly' => 11.9], ['monthly' => 119, 'setup_monthly' => 11.9], Carbon::now()->addDays(45));

        $invoice = $this->upgradeAsStaff($service, $product, Customer::factory()->create(['country' => 'LU']));

        $line = $invoice->items()->where('type', 'upgrade')->firstOrFail();
        $this->assertEqualsWithDelta(135, (float) $line->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta(160.65, (float) $line->unit_price_ttc, 0.001);
        $this->assertUpgradeLineAtGermanRate($invoice);
    }

    public function test_the_renewal_forced_by_an_upgrade_is_split_at_the_rate_of_the_customer(): void
    {
        $this->storeTaxMode(TaxesService::MODE_TAX_INCLUDED);
        [$service, $product] = $this->serviceToUpgrade(['monthly' => 11.9], ['monthly' => 119, 'setup_monthly' => 11.9], Carbon::now()->addDays(2));

        $invoice = $this->upgradeAsStaff($service, $product, Customer::factory()->create(['country' => 'LU']));

        $renewal = $invoice->items()->where('type', 'renewal')->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $renewal->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta(119, (float) $renewal->unit_price_ttc, 0.001);
        $this->assertUpgradeLineAtGermanRate($invoice);
    }

    public function test_an_upgrade_for_a_deleted_customer_is_taxed_like_the_rest_of_its_invoice(): void
    {
        $this->putEnvironment(['STORE_VAT_COUNTRY' => 'BE']);
        $this->customer->delete();
        [$service, $product] = $this->serviceToUpgrade(['monthly' => 10], ['monthly' => 100, 'setup_monthly' => 10]);

        $invoice = $this->upgradeAsStaff($service, $product, null);

        $line = $invoice->items()->where('type', 'upgrade')->firstOrFail();
        $this->assertEqualsWithDelta(12, (float) $line->unit_setup_ttc, 0.001);
        $this->assertLinesTaxedLikeTheInvoice($invoice);
    }

    public function test_a_customer_upgrading_their_own_service_keeps_their_amounts(): void
    {
        [$service, $product] = $this->serviceToUpgrade(['monthly' => 10], ['monthly' => 100, 'setup_monthly' => 10]);

        $this->actingAs($this->customer)
            ->get(route('front.services.upgrade_process', ['service' => $service, 'product' => $product]))
            ->assertRedirect();

        $this->assertUpgradeLineAtGermanRate(Invoice::where('customer_id', $this->customer->id)->firstOrFail());
    }

    private function storeTaxMode(string $mode): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', $mode);
        $settings->save();
    }

    private function serviceToUpgrade(array $currentPrices, array $newPrices, ?Carbon $expiresAt = null): array
    {
        $current = $this->createProductModel('active', 1, $currentPrices);
        $new = $this->createProductModel('active', 1, $newPrices);
        $service = $this->createServiceModel($this->customer->id, 'active', $currentPrices);
        $service->product_id = $current->id;
        $service->billing = 'monthly';
        $service->expires_at = $expiresAt ?? $service->expires_at;
        $service->save();

        return [$service, $new];
    }

    // Real conditions of an admin route: staff on the admin guard, the default guard left on the customer area.
    private function upgradeAsStaff(Service $service, Product $product, ?Customer $browsing): Invoice
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::firstOrFail();
        $admin->role->update(['is_admin' => true]);
        auth('admin')->setUser($admin);
        if ($browsing !== null) {
            auth('web')->setUser($browsing);
        }

        $this->post(route('admin.services.upgrade', ['service' => $service->id]), ['product_id' => $product->id, 'type' => 'invoice'])
            ->assertRedirect();

        $this->assertSame('web', auth()->getDefaultDriver());
        $this->assertSame($browsing === null, auth('web')->guest());

        return Invoice::where('customer_id', $this->customer->id)->firstOrFail();
    }

    private function assertUpgradeLineAtGermanRate(Invoice $invoice): void
    {
        /** @var InvoiceItem $line */
        $line = $invoice->items()->where('type', 'upgrade')->firstOrFail();
        $this->assertGreaterThan(0, (float) $line->unit_price_ht);
        $this->assertEqualsWithDelta(10, (float) $line->unit_setup_ht, 0.001);
        $this->assertEqualsWithDelta(11.9, (float) $line->unit_setup_ttc, 0.001);
        $this->assertEqualsWithDelta($line->unit_price_ht * 1.19, (float) $line->unit_price_ttc, 0.011);
        $this->assertLinesTaxedLikeTheInvoice($invoice);
    }

    private function assertLinesTaxedLikeTheInvoice(Invoice $invoice): void
    {
        $linesTax = $invoice->items->sum(fn (InvoiceItem $item) => $item->unit_price_ttc + $item->unit_setup_ttc - $item->unit_price_ht - $item->unit_setup_ht);
        $this->assertEqualsWithDelta($linesTax, (float) $invoice->fresh()->tax, 0.021);
    }
}
