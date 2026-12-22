<?php

namespace Tests\Feature\Billing;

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

    private function storeTaxMode(string $mode): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', $mode);
        $settings->save();
    }

    private function serviceToUpgrade(string $country, string $billing, ?Carbon $expiresAt, float $currentPrice, float $newPrice, float $newSetup): array
    {
        $customer = Customer::factory()->create(['country' => $country]);
        $current = $this->createProductModel('active', 1, [$billing => $currentPrice]);
        $new = $this->createProductModel('active', 1, [$billing => $newPrice, 'setup_'.$billing => $newSetup]);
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

    private function assertUpgradeLine(Invoice $invoice, float $priceHt, float $priceTtc, float $setupHt, float $setupTtc, float $vatRate): void
    {
        /** @var InvoiceItem $line */
        $line = $invoice->items()->where('type', 'upgrade')->firstOrFail();
        $this->assertEqualsWithDelta($priceHt, (float) $line->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta($priceTtc, (float) $line->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta($setupHt, (float) $line->unit_setup_ht, 0.001);
        $this->assertEqualsWithDelta($setupTtc, (float) $line->unit_setup_ttc, 0.001);
        $this->assertEqualsWithDelta($vatRate, (float) $line->vat_rate, 0.0001);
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
