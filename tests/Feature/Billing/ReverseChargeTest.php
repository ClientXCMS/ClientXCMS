<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Billing\FacturXRenderer;
use App\Services\Billing\InvoiceService;
use App\Services\Core\LocaleService;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class ReverseChargeTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        Notification::fake();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        $this->configure();
    }

    public function test_a_company_of_another_member_state_with_a_confirmed_vat_number_is_invoiced_without_vat_and_with_the_legal_mention(): void
    {
        $line = $this->assertInvoiced(0, 'reverse_charge', $this->company());

        $this->assertSame(__('einvoicing.reverse_charge'), $line->tax_exemption_reason);
        $this->assertStringContainsStringIgnoringCase('autoliquidation', $line->tax_exemption_reason);
    }

    public function test_a_store_with_a_fixed_rate_follows_the_same_rule(): void
    {
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => 21]);

        $this->assertInvoiced(0, 'reverse_charge', $this->company());
        $this->assertInvoiced(21, 'standard', $this->company(['vat_number_validated_at' => null]));
    }

    public function test_a_company_of_northern_ireland_is_outside_the_union_for_a_service(): void
    {
        $this->assertInvoiced(0, 'out_of_scope', $this->company(['vat_number' => 'XI123456789', 'country' => 'GB', 'company_country' => 'GB']));
    }

    #[DataProvider('customersTaxedAsUsual')]
    public function test_every_other_customer_keeps_the_usual_rate(array $customer, float $rate): void
    {
        $this->assertInvoiced($rate, 'standard', $this->company($customer));
    }

    public static function customersTaxedAsUsual(): array
    {
        return [
            'number not confirmed' => [['vat_number_validated_at' => null], 19],
            'individual' => [['customer_type' => Customer::TYPE_INDIVIDUAL], 19],
            'member state of the seller' => [['vat_number' => 'FR32123456789', 'country' => 'FR', 'company_country' => 'FR'], 20],
            'address in another state than the number' => [['country' => 'FR'], 20],
            'other country chosen by the team' => [['company_country' => 'FR'], 19],
            'no number' => [['vat_number' => null], 19],
        ];
    }

    #[DataProvider('storesThatTaxAsUsual')]
    public function test_a_store_that_does_not_sell_services_from_a_member_state_keeps_the_usual_rate(array $settings): void
    {
        $this->configure($settings);

        $this->assertInvoiced(19, 'standard', $this->company());
    }

    public static function storesThatTaxAsUsual(): array
    {
        return [
            'goods' => [['billing_operation_category' => 'goods']],
            'goods and services' => [['billing_operation_category' => 'mixed']],
            'seller without a vat number' => [['billing_vat_number' => null]],
            'seller out of the union' => [['billing_vat_number' => 'CHE123456789']],
        ];
    }

    public function test_a_store_without_vat_writes_no_reverse_charge(): void
    {
        $this->configure(['store_vat_enabled' => false]);

        $this->assertInvoiced(0, 'zero', $this->company());
    }

    public function test_the_rate_the_team_chose_for_a_customer_comes_first(): void
    {
        $this->assertInvoiced(5.5, 'standard', $this->company([], [TaxesService::VAT_PERCENT_METADATA_KEY => '5.5']));
        $this->assertInvoiced(0, 'reverse_charge', $this->company([], [TaxesService::VAT_DISABLED_METADATA_KEY => 'true']));
        $this->assertInvoiced(0, 'zero', $this->company(['vat_number_validated_at' => null], [TaxesService::VAT_DISABLED_METADATA_KEY => 'true']));
    }

    public function test_greece_is_recognised_by_the_prefix_of_its_numbers(): void
    {
        $this->assertInvoiced(0, 'reverse_charge', $this->company(['vat_number' => 'EL123456789', 'country' => 'GR', 'company_country' => 'GR']));
    }

    public function test_a_number_that_is_no_longer_confirmed_brings_vat_back_on_the_next_invoice_only(): void
    {
        $customer = $this->company();
        $issued = $this->invoice($customer);
        $this->assertNotNull($issued->issued_at);
        $before = $issued->items->sole()->getAttributes();

        $customer->update(['vat_number' => 'DE999999999']);

        $this->assertInvoiced(19, 'standard', $customer->fresh());
        $this->assertSame($before, $issued->fresh()->items->sole()->getAttributes());
        $this->assertStringContainsString(__('einvoicing.reverse_charge'), $issued->fresh()->fiscalPartiesForPdf()['buyer']['additional_details']);
    }

    public function test_a_draft_line_follows_the_amounts_typed_by_the_team(): void
    {
        $draft = InvoiceService::createFreshInvoice($this->company()->id, 'EUR', 'Draft');
        $draft->addCustomProduct(['name' => 'Audit', 'description' => '', 'quantity' => 1, 'unit_price_ttc' => 100, 'unit_setup_ttc' => 0]);
        $line = $draft->items()->sole();
        $this->assertSame(['reverse_charge', __('einvoicing.reverse_charge')], [$line->tax_category, $line->tax_exemption_reason]);

        $line->update(['unit_price_ttc' => 119]);
        $this->assertSame(['standard', null], [$line->fresh()->tax_category, $line->fresh()->tax_exemption_reason]);

        $line->update(['unit_price_ttc' => 100]);
        $this->assertSame(['reverse_charge', __('einvoicing.reverse_charge')], [$line->fresh()->tax_category, $line->fresh()->tax_exemption_reason]);
    }

    public function test_the_invoice_and_its_credit_note_carry_the_mention_and_both_vat_numbers(): void
    {
        $invoice = $this->invoice($this->company());
        $creditNote = CreditNote::create(['credit_note_number' => 'AV-2026-0001', 'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'amount' => 40, 'tax' => 0, 'currency' => 'EUR']);

        foreach ([$invoice, $creditNote] as $document) {
            $rendered = (new FacturXRenderer)->render($document);
            $text = preg_replace('/\s+/', ' ', (new Parser)->parseContent($rendered->pdf)->getText());

            $this->assertStringContainsStringIgnoringCase('autoliquidation', $text);
            foreach (['FR32123456789', 'DE123456789'] as $number) {
                $this->assertStringContainsString($number, $text);
                $this->assertStringContainsString('schemeID="VA">'.$number.'<', $rendered->xml);
            }
            $this->assertSame(['AE'], array_values(array_unique($this->elements($rendered->xml, 'CategoryCode'))));
            $this->assertSame(['VATEX-EU-AE'], $this->elements($rendered->xml, 'ExemptionReasonCode'));
            $this->assertSame([__('einvoicing.reverse_charge')], $this->elements($rendered->xml, 'ExemptionReason'));
            $this->assertSame([0.0], array_map('floatval', $this->elements($rendered->xml, 'TaxTotalAmount')));
        }
    }

    public function test_the_customer_reads_the_mention_on_the_invoice_and_the_rule_on_the_profile(): void
    {
        $customer = $this->company(['billing_details' => 'Order 42']);
        $invoice = $this->invoice($customer);

        $this->actingAs($customer)->get(route('front.invoices.show', ['invoice' => $invoice]))->assertOk()->assertSee(__('einvoicing.reverse_charge'))->assertSee('Order 42');
        $this->get(route('front.profile.index'))->assertOk()->assertSee(__('einvoicing.profile.reverse_charge'));
    }

    public function test_the_customer_taxed_as_usual_reads_neither(): void
    {
        $customer = $this->company(['vat_number_validated_at' => null]);
        $invoice = $this->invoice($customer);

        $this->actingAs($customer)->get(route('front.invoices.show', ['invoice' => $invoice]))->assertOk()->assertDontSee(__('einvoicing.reverse_charge'));
        $this->get(route('front.profile.index'))->assertOk()->assertDontSee(__('einvoicing.profile.reverse_charge'));
    }

    private function configure(array $settings = []): void
    {
        $service = app(SettingsService::class);
        $service->set($settings + [
            'store_vat_enabled' => true,
            'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY,
            'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'billing_mode' => 'invoice',
            'billing_operation_category' => 'services',
            'billing_vat_number' => 'FR32123456789',
            'billing_legal_name' => 'Hosting SAS',
            'billing_address' => '1 rue du Test',
            'billing_zipcode' => '69001',
            'billing_city' => 'Lyon',
            'billing_country' => 'FR',
        ]);
        $service->save();
    }

    private function company(array $attributes = [], array $metadata = []): Customer
    {
        $customer = Customer::factory()->create();
        $customer->forceFill($attributes + [
            'customer_type' => Customer::TYPE_BUSINESS, 'legal_name' => 'Beispiel GmbH', 'country' => 'DE',
            'address' => 'Hauptstrasse 1', 'zipcode' => '10115', 'city' => 'Berlin', 'region' => 'Berlin',
            'vat_number' => 'DE123456789', 'vat_number_validated_at' => now(), 'company_country' => 'DE', 'billing_details' => null,
        ])->save();
        foreach ($metadata as $key => $value) {
            $customer->attachMetadata($key, $value);
        }

        return $customer->fresh();
    }

    private function invoice(Customer $customer): Invoice
    {
        return InvoiceService::createInvoiceFromProduct($customer, $this->createProductModel('active', 1, ['monthly' => 100]), 'monthly', 'USD')->fresh();
    }

    private function assertInvoiced(float $rate, string $category, Customer $customer): InvoiceItem
    {
        $invoice = $this->invoice($customer);
        $line = $invoice->items->sole();
        $this->assertSame([100.0, $rate, 100.0 + $rate], array_map('floatval', [$invoice->subtotal, $invoice->tax, $invoice->total]));
        $this->assertSame([$rate, 100.0 + $rate, $category], [(float) $line->vat_rate, (float) $line->unit_price_ttc, $line->tax_category]);

        return $line;
    }

    private function elements(string $xml, string $element): array
    {
        preg_match_all('#<ram:'.$element.'(?: [^>]*)?>([^<]+)</ram:'.$element.'>#', $xml, $matches);

        return array_map('html_entity_decode', $matches[1]);
    }
}
