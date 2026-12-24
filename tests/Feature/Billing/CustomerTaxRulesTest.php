<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Services\Billing\InvoiceService;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class CustomerTaxRulesTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    public function test_an_exempt_customer_is_invoiced_without_vat_in_every_mode_of_the_store(): void
    {
        foreach ([TaxesService::VAT_RATE_FIXED => 21, TaxesService::VAT_RATE_BY_COUNTRY => null, TaxesService::VAT_RATE_BY_COMPANY_COUNTRY => null] as $mode => $fixedRate) {
            $this->taxStore($mode, $fixedRate);
            $invoice = $this->invoiceFor([TaxesService::VAT_DISABLED_METADATA_KEY => 'true']);

            $this->assertSame([100.0, 0.0, 100.0, 0.0], $this->amounts($invoice), $mode);
        }
    }

    public function test_a_customer_rate_applies_in_a_store_with_a_fixed_rate(): void
    {
        $this->taxStore(TaxesService::VAT_RATE_FIXED, 21);

        $this->assertSame([100.0, 5.5, 105.5, 5.5], $this->amounts($this->invoiceFor([TaxesService::VAT_PERCENT_METADATA_KEY => '5.5'])));
        $this->assertSame([100.0, 0.0, 100.0, 0.0], $this->amounts($this->invoiceFor([TaxesService::VAT_PERCENT_METADATA_KEY => '0'])));
        $this->assertSame([100.0, 21.0, 121.0, 21.0], $this->amounts($this->invoiceFor([])));
    }

    public function test_an_issued_invoice_keeps_its_vat_when_its_customer_becomes_exempt(): void
    {
        $this->taxStore(TaxesService::VAT_RATE_FIXED, 21);
        $invoice = $this->invoiceFor([]);
        $this->assertNotNull($invoice->fresh()->issued_at);
        $invoice->customer->attachMetadata(TaxesService::VAT_DISABLED_METADATA_KEY, 'true');

        try {
            Invoice::find($invoice->id)->recalculate();
        } catch (\LogicException) {
        }

        $this->assertSame([100.0, 21.0, 121.0, 21.0], $this->amounts($invoice));
    }

    private function taxStore(string $mode, ?int $fixedRate): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', $mode);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED);
        $settings->save();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => $fixedRate, 'STORE_VAT_COUNTRY' => null]);
    }

    private function invoiceFor(array $metadata): Invoice
    {
        $customer = Customer::factory()->create(['country' => 'DE']);
        foreach ($metadata as $key => $value) {
            $customer->attachMetadata($key, $value);
        }

        return InvoiceService::createInvoiceFromProduct($customer->fresh(), $this->createProductModel('active', 1, ['monthly' => 100]), 'monthly', 'USD');
    }

    private function amounts(Invoice $invoice): array
    {
        $fresh = Invoice::with('items')->findOrFail($invoice->id);

        return array_map('floatval', [$fresh->subtotal, $fresh->tax, $fresh->total, $fresh->items->sole()->vat_rate]);
    }
}
