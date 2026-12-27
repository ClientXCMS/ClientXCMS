<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Services\Billing\FacturXRenderer;
use App\Services\Billing\InvoiceService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Smalot\PdfParser\Parser;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class CustomerOutsideUnionTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private const FIXED = ['STORE_FIXED_VAT_RATE' => 20];

    protected function setUp(): void
    {
        parent::setUp();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        Setting::updateSettings([
            'store_vat_enabled' => 'true', 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'billing_operation_category' => 'services', 'billing_vat_number' => 'BG123456789', 'billing_country' => 'BG',
        ]);
    }

    #[DataProvider('profilesNamingTwoCountries')]
    public function test_the_country_of_a_confirmed_number_wins_over_an_address_outside_the_union(array $customer, float $rate): void
    {
        $this->assertInvoiced($rate, $customer + ['country' => 'US', 'customer_type' => Customer::TYPE_BUSINESS]);
    }

    public static function profilesNamingTwoCountries(): array
    {
        return [
            'confirmed number of a member state' => [['company_country' => 'DE'], 19],
            'country outside the Union chosen by the team' => [['company_country' => 'CH'], 0],
            'individual' => [['customer_type' => Customer::TYPE_INDIVIDUAL, 'company_country' => 'DE'], 0],
        ];
    }

    /** The table that a store of a member state expects, whatever the way it sets its rates. */
    #[DataProvider('customersOfABulgarianStore')]
    public function test_a_store_of_a_member_state_invoices_each_customer_at_the_expected_rate(array $customer, float $byCountry, float $fixed): void
    {
        $this->assertInvoiced($byCountry, $customer);

        Setting::updateSettings(['store_vat_rate' => TaxesService::VAT_RATE_BY_COMPANY_COUNTRY]);
        $this->assertInvoiced($byCountry, $customer);

        Setting::updateSettings(['store_vat_rate' => TaxesService::VAT_RATE_FIXED]);
        $this->putEnvironment(self::FIXED);
        $this->assertInvoiced($fixed, $customer);
    }

    public static function customersOfABulgarianStore(): array
    {
        $company = fn (string $country, ?string $number = null) => ['country' => $country, 'customer_type' => Customer::TYPE_BUSINESS, 'vat_number' => $number, 'vat_number_validated_at' => $number ? '2026-12-01' : null, 'company_country' => $number ? $country : null];

        return [
            'individual of the same state' => [['country' => 'BG'], 20, 20],
            'company of the same state' => [$company('BG', 'BG987654321'), 20, 20],
            'individual of another member state' => [['country' => 'DE'], 19, 20],
            'company of another member state, number confirmed' => [$company('DE', 'DE123456789'), 0, 0],
            'company of another member state, number not confirmed' => [$company('DE'), 19, 20],
            'individual of Monaco' => [['country' => 'MC'], 20, 20],
            'individual outside the Union' => [['country' => 'US'], 0, 0],
            'company outside the Union' => [$company('CH'), 0, 0],
            'individual of the United Kingdom' => [['country' => 'GB'], 0, 0],
            'individual of a French territory outside the VAT area' => [['country' => 'NC'], 0, 0],
        ];
    }

    #[TestWith([null])]
    #[TestWith(['CHE-123.456.788'])]
    #[TestWith(['XI123456789'])]
    public function test_a_store_without_the_number_of_a_member_state_keeps_its_rates(?string $number): void
    {
        Setting::updateSettings(['billing_vat_number' => $number]);
        $this->assertInvoiced(20, ['country' => 'US']);
        $this->assertInvoiced(20, ['country' => 'GB']);
        $this->assertInvoiced(20, ['country' => 'US', 'customer_type' => Customer::TYPE_BUSINESS, 'company_country' => 'DE']);

        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => 8.1]);
        $this->assertInvoiced(8.1, ['country' => 'CH']);
    }

    public function test_the_rates_that_staff_enter_win(): void
    {
        Setting::updateSettings(['store_vat_rate_corrections' => json_encode([['country' => 'CH', 'rate' => 8.1, 'from' => '2024-01-01', 'source' => 'Law']]), 'store_vat_rate_unlisted' => '5']);

        foreach ([[], self::FIXED] as $environment) {
            $this->putEnvironment($environment);
            $this->assertInvoiced(8.1, ['country' => 'CH']);
            $this->assertInvoiced(5, ['country' => 'US']);
        }
    }

    public function test_the_own_rate_of_a_customer_wins(): void
    {
        $customer = Customer::factory()->create(['country' => 'US']);
        $customer->attachMetadata(TaxesService::VAT_PERCENT_METADATA_KEY, 12);

        $this->assertEquals(12, TaxesService::getVatPercent(null, $customer->fresh()));
    }

    #[TestWith(['ZZ'])]
    #[TestWith(['EU'])]
    #[TestWith(['U'])]
    #[TestWith([''])]
    public function test_a_country_that_does_not_exist_is_never_free_of_tax(string $country): void
    {
        $customer = Customer::factory()->make(['country' => $country]);
        $this->assertEquals(20, TaxesService::getVatPercent(null, $customer));

        Setting::updateSettings(['store_vat_rate_unlisted' => '0']);
        $this->assertEquals(20, TaxesService::getVatPercent(null, $customer));

        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => 21]);
        $this->assertEquals(21, TaxesService::getVatPercent(null, $customer));
    }

    public function test_a_visitor_and_a_store_without_tax_are_not_concerned(): void
    {
        $this->assertEquals(20, TaxesService::getVatPercent());

        Setting::updateSettings(['store_vat_enabled' => 'false', 'store_vat_rate_unlisted' => '5']);
        $this->assertEquals(0, TaxesService::getVatPercent(null, Customer::factory()->create(['country' => 'US'])));
        $this->assertSame('zero', $this->invoice(['country' => 'US'])->items->sole()->tax_category);
    }

    public function test_the_invoice_says_that_the_service_is_out_of_the_scope_of_the_tax(): void
    {
        $line = $this->invoice(['country' => 'US'])->items->sole();
        $this->assertSame(['out_of_scope', __('einvoicing.out_of_scope')], [$line->tax_category, $line->tax_exemption_reason]);

        Setting::updateSettings(['billing_operation_category' => 'goods']);
        $this->assertSame('zero', $this->invoice(['country' => 'US'])->items->sole()->tax_category);
    }

    public function test_a_line_that_staff_tax_again_leaves_the_category(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma']);
        $line = $this->invoice(['country' => 'US'])->items->sole();

        $line->update(['unit_price_ttc' => 120]);

        $this->assertSame(['standard', null], [$line->fresh()->tax_category, $line->fresh()->tax_exemption_reason]);
    }

    public function test_the_electronic_invoice_and_its_credit_note_follow_the_rules_of_the_category(): void
    {
        Setting::updateSettings(['billing_mode' => 'invoice', 'billing_vat_number' => 'FR32123456789', 'billing_siren' => '123456789', 'billing_legal_name' => 'Hosting SAS', 'billing_address' => '1 rue du Test', 'billing_zipcode' => '69001', 'billing_city' => 'Lyon', 'billing_country' => 'FR']);
        $invoice = $this->invoice(['country' => 'CH', 'customer_type' => Customer::TYPE_BUSINESS, 'legal_name' => 'Beispiel AG', 'vat_number' => 'CHE123456788', 'address' => 'Hauptstrasse 1', 'zipcode' => '8001', 'city' => 'Zurich', 'region' => 'Zurich']);
        $creditNote = CreditNote::create(['credit_note_number' => 'AV-2026-0001', 'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'amount' => 40, 'tax' => 0, 'currency' => 'USD']);

        foreach ([$invoice, $creditNote] as $document) {
            $rendered = (new FacturXRenderer)->render($document);
            $text = preg_replace('/\s+/', ' ', (new Parser)->parseContent($rendered->pdf)->getText());

            $this->assertStringContainsString(__('einvoicing.out_of_scope'), $text);
            $this->assertStringContainsString('FR32123456789', $text);
            $this->assertStringNotContainsStringIgnoringCase('autoliquidation', $text);
            $this->assertSame(['O'], array_values(array_unique($this->elements($rendered->xml, 'CategoryCode'))));
            $this->assertSame(['VATEX-EU-O'], $this->elements($rendered->xml, 'ExemptionReasonCode'));
            $this->assertSame([], $this->elements($rendered->xml, 'RateApplicablePercent'));
            $this->assertStringNotContainsString('schemeID="VA"', $rendered->xml);
        }
    }

    public function test_an_invoice_that_mixes_the_category_with_another_stays_a_valid_electronic_invoice(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma', 'billing_vat_number' => 'FR32123456789', 'billing_siren' => '123456789', 'billing_legal_name' => 'Hosting SAS', 'billing_address' => '1 rue du Test', 'billing_zipcode' => '69001', 'billing_city' => 'Lyon', 'billing_country' => 'FR']);
        $invoice = $this->invoice(['country' => 'US']);
        $invoice->items()->create(['name' => 'Assistance', 'description' => 'Assistance', 'quantity' => 1, 'unit_price_ht' => 50, 'unit_price_ttc' => 60, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'service', 'related_id' => 0]);
        $invoice->unsetRelation('items')->recalculate();

        $xml = (new FacturXRenderer)->render($invoice->fresh())->xml;

        $this->assertEqualsCanonicalizing(['Z', 'S'], array_values(array_unique($this->elements($xml, 'CategoryCode'))));
        $this->assertStringContainsString('schemeID="VA">FR32123456789<', $xml);
    }

    public function test_a_price_entered_with_tax_is_the_price_paid_outside_the_union(): void
    {
        Setting::updateSettings(['store_mode_tax' => TaxesService::MODE_TAX_INCLUDED]);

        $invoice = $this->invoice(['country' => 'US'], 120);

        $this->assertSame([120.0, 0.0, 120.0], $this->amounts($invoice));
    }

    public function test_an_invoice_already_created_keeps_its_amounts(): void
    {
        Setting::updateSettings(['billing_vat_number' => null, 'billing_mode' => 'proforma']);
        $invoice = $this->invoice(['country' => 'US']);
        Setting::updateSettings(['billing_vat_number' => 'BG123456789']);

        $invoice->recalculate();

        $this->assertSame([100.0, 20.0, 120.0], $this->amounts($invoice->fresh()));
    }

    private function invoice(array $customer, float $price = 100): Invoice
    {
        $owner = Customer::factory()->create();
        $owner->forceFill($customer + ['customer_type' => Customer::TYPE_INDIVIDUAL, 'vat_number' => null, 'vat_number_validated_at' => null, 'company_country' => null])->saveQuietly();

        return InvoiceService::createInvoiceFromProduct($owner->fresh(), $this->createProductModel('active', 1, ['monthly' => $price]), 'monthly', 'USD')->fresh();
    }

    private function elements(string $xml, string $element): array
    {
        preg_match_all('#<ram:'.$element.'(?: [^>]*)?>([^<]+)</ram:'.$element.'>#', $xml, $matches);

        return $matches[1];
    }

    private function amounts(Invoice $invoice): array
    {
        return array_map('floatval', [$invoice->subtotal, $invoice->tax, $invoice->total]);
    }

    private function assertInvoiced(float $rate, array $customer): void
    {
        $this->assertEqualsWithDelta([100.0, $rate, 100.0 + $rate], $this->amounts($this->invoice($customer)), 0.001);
    }
}
