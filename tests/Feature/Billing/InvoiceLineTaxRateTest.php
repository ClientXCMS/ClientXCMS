<?php

namespace Tests\Feature\Billing;

use App\Core\Environment\RuntimeEnvironment;
use App\Models\Account\Customer;
use App\Services\Billing\InvoiceService;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceLineTaxRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED);
        $settings->save();
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_an_invoice_created_from_a_product_is_taxed_for_its_customer_without_a_session(): void
    {
        $customer = Customer::factory()->create(['country' => 'DE']);
        $product = $this->createProductModel('active', 1, ['monthly' => 100, 'setup_monthly' => 10]);
        $this->assertGuest();

        $invoice = InvoiceService::createInvoiceFromProduct($customer, $product, 'monthly', 'USD');

        $this->assertLineTaxedAt(19, 119, 11.9, $invoice);
    }

    public function test_an_invoice_created_from_a_product_ignores_the_customer_logged_in_the_same_browser(): void
    {
        $customer = Customer::factory()->create(['country' => 'DE']);
        $product = $this->createProductModel('active', 1, ['monthly' => 100, 'setup_monthly' => 10]);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $invoice = InvoiceService::createInvoiceFromProduct($customer, $product, 'monthly', 'USD');

        $this->assertLineTaxedAt(19, 119, 11.9, $invoice);
    }

    public function test_a_price_entered_with_tax_is_split_at_the_rate_of_the_invoice_customer(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_INCLUDED);
        $settings->save();
        $customer = Customer::factory()->create(['country' => 'DE']);
        $product = $this->createProductModel('active', 1, ['monthly' => 119, 'setup_monthly' => 11.9]);
        $this->assertGuest();

        $invoice = InvoiceService::createInvoiceFromProduct($customer, $product, 'monthly', 'USD');

        $item = $invoice->items()->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $item->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta(10, (float) $item->unit_setup_ht, 0.001);
        $this->assertLineTaxedAt(19, 119, 11.9, $invoice);
    }

    private function assertLineTaxedAt(float $rate, float $priceTtc, float $setupTtc, $invoice): void
    {
        $item = $invoice->items()->firstOrFail();
        $this->assertEqualsWithDelta($priceTtc, (float) $item->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta($setupTtc, (float) $item->unit_setup_ttc, 0.001);
        $this->assertEqualsWithDelta($rate, (float) $item->vat_rate, 0.001);
        $this->assertEqualsWithDelta(20.9, (float) $invoice->fresh()->tax, 0.001);
    }
}
