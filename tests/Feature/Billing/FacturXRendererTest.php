<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Billing\FacturXRenderer;
use App\Services\Billing\InvoiceService;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class FacturXRendererTest extends TestCase
{
    use RefreshDatabase;

    private function issuedInvoice(?Customer $customer = null, array $buyer = []): Invoice
    {
        $customer ??= Customer::factory()->create();
        $address = ['address' => '1 rue du Test', 'zipcode' => '69001', 'city' => 'Lyon', 'country' => 'FR'];
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'invoice_number' => 'CTX-2026-0001',
            'currency' => 'EUR',
            'subtotal' => 1500,
            'tax' => 300,
            'total' => 1800,
            'billing_snapshot' => [
                'seller' => ['legal_name' => 'Hébergeur SAS', 'vat_number' => 'FR32123456789', 'address' => $address],
                'buyer' => $buyer + ['legal_name' => 'Client SARL', 'address' => $address],
            ],
        ]);
        InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'name' => 'Serveur dédié',
            'unit_price_ht' => 1500,
            'unit_price_ttc' => 1800,
            'vat_rate' => 20,
        ]);

        return $invoice->fresh();
    }

    private function amount(string $xml, string $element): float
    {
        $this->assertSame(1, preg_match('#<ram:'.$element.'[^>]*>([^<]+)</ram:'.$element.'>#', $xml, $match), $element);

        return (float) $match[1];
    }

    public function test_an_invoice_is_rendered_as_a_pdf_that_carries_its_xml(): void
    {
        $invoice = $this->issuedInvoice();

        $document = (new FacturXRenderer)->render($invoice);

        $this->assertStringStartsWith('%PDF-', $document->pdf);
        $this->assertSame($document->xml, ZugferdDocumentPdfReader::getXmlFromContent($document->pdf));
        $this->assertStringContainsString($invoice->invoice_number, (new Parser)->parseContent($document->pdf)->getText());
        $this->assertStringContainsString('<ram:ID>'.$invoice->invoice_number.'</ram:ID>', $document->xml);
        $this->assertStringContainsString('<ram:TypeCode>380</ram:TypeCode>', $document->xml);
        $this->assertSame(1500.0, $this->amount($document->xml, 'TaxBasisTotalAmount'));
        $this->assertSame(300.0, $this->amount($document->xml, 'TaxTotalAmount'));
        $this->assertSame(1800.0, $this->amount($document->xml, 'GrandTotalAmount'));
    }

    public function test_the_address_of_the_customer_and_both_vat_numbers_are_written_as_typed(): void
    {
        setting()->set(['billing_legal_name' => 'Hébergeur SAS', 'billing_address' => '1 rue du Test', 'billing_zipcode' => '69001', 'billing_city' => 'Lyon', 'billing_country' => 'FR', 'billing_vat_number' => 'FR32123456789']);
        setting()->save();
        $customer = Customer::factory()->create();
        $customer->forceFill(['customer_type' => Customer::TYPE_BUSINESS, 'legal_name' => 'Client SARL', 'vat_number' => 'FR45987654321', 'address' => "2 rue de l'Église", 'address2' => null, 'zipcode' => '35000', 'city' => 'Rennes', 'country' => 'FR'])->save();
        $invoice = InvoiceService::createInvoiceFromProduct($customer->fresh(), $this->createProductModel('active', 1, ['monthly' => 100]), 'monthly', 'USD');
        $invoice->issue();
        $snapshot = $invoice->fresh()->billing_snapshot;
        $this->assertSame(["2 rue de l'Église", '35000', 'Rennes', 'FR'], array_map(fn (string $field) => (string) data_get($snapshot, 'buyer.address.'.$field), ['address', 'zipcode', 'city', 'country']));

        // An invoice issued before its snapshot kept the address reads it from its billing address.
        foreach ([$snapshot, ['buyer' => ['address' => []] + $snapshot['buyer']] + $snapshot] as $stored) {
            $invoice->forceFill(['billing_snapshot' => $stored])->saveQuietly();
            $xml = simplexml_load_string((new FacturXRenderer)->render($invoice->fresh())->xml);

            $this->assertSame(["2 rue de l'Église", '35000', 'Rennes', 'FR'], array_map(
                fn (string $element) => (string) $xml->xpath('//ram:BuyerTradeParty/ram:PostalTradeAddress/ram:'.$element)[0],
                ['LineOne', 'PostcodeCode', 'CityName', 'CountryID']
            ));
            foreach (['Seller' => 'FR32123456789', 'Buyer' => 'FR45987654321'] as $party => $number) {
                $this->assertSame([$number], array_map('strval', $xml->xpath('//ram:'.$party.'TradeParty/ram:SpecifiedTaxRegistration/ram:ID[@schemeID="VA"]')));
            }
        }
    }

    /** The address recorded on the invoice is then a list of empty fields, which cannot be printed. */
    public function test_a_store_without_an_address_still_shows_its_invoices_and_credit_notes(): void
    {
        Setting::updateSettings(['app_address' => null, 'billing_address' => null]);
        $invoice = InvoiceService::createInvoiceFromProduct(Customer::factory()->create(), $this->createProductModel('active', 1, ['monthly' => 100]), 'monthly', 'USD');
        $invoice->update(['paymethod' => $this->createGatewayModel()->uuid]);
        $invoice->issue();
        $invoice = $invoice->fresh();
        $this->assertIsArray($invoice->billing_snapshot['seller']['address']);
        $creditNote = CreditNote::create(['credit_note_number' => 'AV-2026-0001', 'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'amount' => 100, 'tax' => 20, 'currency' => 'USD']);

        $this->assertNull($invoice->fiscalPartiesForPdf()['seller']['address']);
        foreach ([$invoice, $creditNote] as $document) {
            $this->assertStringContainsString($document->identifier(), $this->text($document->generatePdf(false)->output()));
        }
        $this->actingAs($invoice->customer)->get(route('front.invoices.show', $invoice))->assertOk();
        $this->performAdminAction('GET', route('admin.invoices.show', $invoice))->assertOk();
    }

    public function test_the_invoice_of_a_private_customer_carries_the_name_recorded_on_it(): void
    {
        $customer = Customer::factory()->create();
        $customer->forceFill(['customer_type' => Customer::TYPE_INDIVIDUAL, 'legal_name' => null, 'company_name' => null, 'firstname' => 'Zoé', 'lastname' => "D'Arc"])->save();
        $invoice = $this->issuedInvoice($customer, ['type' => Customer::TYPE_INDIVIDUAL, 'legal_name' => null]);
        $invoice->forceFill(['billing_address' => $customer->generateBillingAddress()])->saveQuietly();
        $customer->forceFill(['firstname' => 'Renamed', 'lastname' => 'Later'])->save();

        $xml = simplexml_load_string((new FacturXRenderer)->render($invoice->fresh())->xml);

        $this->assertSame("Zoé D'Arc", (string) $xml->xpath('//ram:BuyerTradeParty/ram:Name')[0]);
    }

    #[TestWith([Customer::TYPE_BUSINESS])]
    #[TestWith([Customer::TYPE_ASSOCIATION])]
    public function test_the_invoice_of_an_organisation_still_requires_its_legal_name(string $type): void
    {
        $invoice = $this->issuedInvoice(null, ['type' => $type, 'legal_name' => null]);

        $this->expectExceptionMessage('Le nom légal acheteur est requis.');

        (new FacturXRenderer)->render($invoice);
    }

    public function test_the_credit_applied_to_an_invoice_is_shown_as_already_paid(): void
    {
        $invoice = $this->issuedInvoice();
        $invoice->forceFill(['balance' => 600, 'issued_at' => now()])->saveQuietly();

        $document = (new FacturXRenderer)->render($invoice->fresh());

        $this->assertSame(1500.0, $this->amount($document->xml, 'TaxBasisTotalAmount'));
        $this->assertSame(300.0, $this->amount($document->xml, 'TaxTotalAmount'));
        $this->assertSame(1800.0, $this->amount($document->xml, 'GrandTotalAmount'));
        $this->assertSame(600.0, $this->amount($document->xml, 'TotalPrepaidAmount'));
        $this->assertSame(1200.0, $this->amount($document->xml, 'DuePayableAmount'));
        $this->assertStringNotContainsString('SpecifiedTradeAllowanceCharge', $document->xml);
    }

    public function test_the_tax_of_an_invoice_with_many_small_lines_is_rounded_once_per_rate(): void
    {
        $invoice = $this->issuedInvoice();
        $invoice->items()->update(['unit_price_ht' => 0.33, 'unit_price_ttc' => 0.396]);
        foreach (range(1, 9) as $ignored) {
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'unit_price_ht' => 0.33, 'unit_price_ttc' => 0.396, 'vat_rate' => 20]);
        }
        $invoice->unsetRelation('items')->recalculate();

        $document = (new FacturXRenderer)->render($invoice->fresh());

        $this->assertSame(3.3, $this->amount($document->xml, 'TaxBasisTotalAmount'));
        $this->assertSame(0.66, $this->amount($document->xml, 'TaxTotalAmount'));
        $this->assertSame(3.96, (float) $invoice->fresh()->total);
    }

    public function test_a_credit_note_is_rendered_with_the_number_of_its_invoice(): void
    {
        $invoice = $this->issuedInvoice();
        $creditNote = CreditNote::create([
            'credit_note_number' => 'AV-2026-0001',
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'amount' => 100,
            'tax' => 20,
            'currency' => 'EUR',
        ]);

        $document = (new FacturXRenderer)->render($creditNote);

        $this->assertStringStartsWith('%PDF-', $document->pdf);
        $this->assertStringContainsString('<ram:TypeCode>381</ram:TypeCode>', $document->xml);
        $this->assertStringContainsString('<ram:IssuerAssignedID>'.$invoice->invoice_number.'</ram:IssuerAssignedID>', $document->xml);
        $this->assertSame(120.0, $this->amount($document->xml, 'GrandTotalAmount'));
    }

    private function invoiceWithRates(array $amounts, int $discount = 0): Invoice
    {
        $coupon = $discount > 0 ? $this->createCouponModel('percent', ['monthly' => $discount]) : null;
        $invoice = $this->issuedInvoice();
        $invoice->items()->forceDelete();
        foreach ($amounts as $rate => $amount) {
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'unit_price_ht' => $amount, 'unit_price_ttc' => $amount * (1 + (float) $rate / 100), 'vat_rate' => (float) $rate, 'discount' => $coupon?->discountArray($amount, 0, 'monthly') ?? []]);
        }
        $invoice->unsetRelation('items')->recalculate();

        return $invoice->fresh();
    }

    private function creditNote(Invoice $invoice, float $ttc): CreditNote
    {
        $invoice->forceFill(['status' => Invoice::STATUS_PAID])->saveQuietly();
        $this->actingAs($this->createAdminModel(), 'admin')
            ->post(route('admin.customers.credit_notes.store', $invoice->customer), ['invoice_id' => $invoice->id, 'amount' => $ttc])
            ->assertSessionHasNoErrors();

        return CreditNote::where('invoice_id', $invoice->id)->latest('id')->firstOrFail();
    }

    /**
     * @return array<string, float> net amount of the lines, by rate
     */
    private function linesByRate(string $xml): array
    {
        $document = new \DOMDocument;
        $document->loadXML($xml);
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $lines = [];
        foreach ($xpath->query('//ram:IncludedSupplyChainTradeLineItem') as $line) {
            $rate = (string) (float) $xpath->evaluate('string(.//ram:RateApplicablePercent)', $line);
            $this->assertArrayNotHasKey($rate, $lines);
            $lines[$rate] = (float) $xpath->evaluate('string(.//ram:LineTotalAmount)', $line);
        }
        ksort($lines);

        return $lines;
    }

    public function test_a_credit_note_has_one_line_per_rate_of_its_invoice(): void
    {
        $invoice = $this->invoiceWithRates(['0' => 500, '20' => 1000]);

        $document = (new FacturXRenderer)->render($this->creditNote($invoice, 170));

        $this->assertEquals(['0' => 50.0, '20' => 100.0], $this->linesByRate($document->xml));
        $this->assertSame(150.0, $this->amount($document->xml, 'TaxBasisTotalAmount'));
        $this->assertSame(20.0, $this->amount($document->xml, 'TaxTotalAmount'));
        $this->assertSame(170.0, $this->amount($document->xml, 'GrandTotalAmount'));
    }

    public function test_the_lines_of_a_credit_note_add_up_to_its_recorded_amounts(): void
    {
        $invoice = $this->invoiceWithRates(['5.5' => 7.03, '10' => 3.33, '20' => 10.01]);

        foreach ([0.07, 1.99, 3.37, 5.55, 9.13] as $ttc) {
            $creditNote = $this->creditNote($invoice, $ttc);

            $document = (new FacturXRenderer)->render($creditNote);

            $this->assertSame(round($creditNote->amount, 2), $this->amount($document->xml, 'TaxBasisTotalAmount'), "HT $ttc");
            $this->assertSame(round($creditNote->tax, 2), $this->amount($document->xml, 'TaxTotalAmount'), "TVA $ttc");
        }
    }

    /** The PDF read here is the one stored and sealed when the credit note is created. */
    #[TestWith([['0' => 500, '20' => 1000], 170, ['0' => 50, '20' => 100]])]
    #[TestWith([['0' => 500, '20' => 1000], 1700, ['0' => 500, '20' => 1000]])]
    #[TestWith([['0' => 80, '20' => 60], 1.05, ['0' => 0.55, '20' => 0.42]])]
    #[TestWith([['19' => 100, '20' => 50], 33.33, ['19' => 18.62, '20' => 9.31]])]
    #[TestWith([['0' => 400, '20' => 500], 11.25, ['0' => 4.51, '20' => 5.62]])]
    #[TestWith([['0' => 500, '20' => 1000], 850, ['0' => 250, '20' => 500], 50])]
    public function test_the_pdf_of_a_credit_note_gives_the_base_and_the_tax_of_each_rate(array $amounts, float $ttc, array $bases, int $discount = 0): void
    {
        Storage::fake();
        $creditNote = $this->creditNote($this->invoiceWithRates($amounts, $discount), $ttc);
        $text = $this->text(Storage::get($creditNote->getPdfPath()));

        $tax = 0;
        foreach ($bases as $rate => $base) {
            $taxOfRate = round($base * (float) $rate / 100, 2);
            $tax += $taxOfRate;
            $this->assertEquals(['base' => $base, 'tax' => $taxOfRate], $creditNote->taxesByRate()[$rate]);
            $this->assertStringContainsString(__('store.vat')." $rate % (".formatted_price($base, 'EUR').') '.formatted_price($taxOfRate, 'EUR'), $text);
        }
        $this->assertEqualsWithDelta($creditNote->tax, $tax, 0.001);
        $this->assertStringContainsString(__('store.subtotal').' '.formatted_price(array_sum($bases), 'EUR'), $text);
        $this->assertEqualsWithDelta([$ttc, array_sum($bases)], [$creditNote->amount + $creditNote->tax, $creditNote->amount], 0.001);
    }

    /** A detail that does not add up to the tax given back would contradict the document. */
    #[TestWith([['0' => 500, '20' => 1000], 170, 45])]
    #[TestWith([['19' => 126.71, '20' => 0.92], 148.15, 23.65])]
    #[TestWith([['20' => 1000], 120, 20])]
    public function test_the_pdf_of_a_credit_note_keeps_a_single_line_of_tax_without_a_certain_detail(array $amounts, float $ttc, float $tax): void
    {
        $creditNote = $this->creditNote($this->invoiceWithRates($amounts), $ttc)->forceFill(['tax' => $tax]);

        $this->assertSame([], $creditNote->taxesByRate());
        $this->assertStringContainsString(__('store.vat').' '.formatted_price($tax, 'EUR'), $this->text($creditNote->generatePdf(false)->output()));
    }

    private function text(string $pdf): string
    {
        return preg_replace('/\s+/', ' ', (new Parser)->parseContent($pdf)->getText());
    }

    public function test_a_credit_note_of_a_single_rate_keeps_the_rate_of_its_invoice(): void
    {
        $invoice = $this->invoiceWithRates(['20' => 10]);

        $document = (new FacturXRenderer)->render($this->creditNote($invoice, 0.99));

        $this->assertEquals(['20' => 0.83], $this->linesByRate($document->xml));
    }

    public function test_a_credit_note_on_an_invoice_without_recorded_rates_keeps_its_own_rate(): void
    {
        $invoice = $this->issuedInvoice();
        $invoice->items()->toBase()->update(['vat_rate' => null]);

        $document = (new FacturXRenderer)->render($this->creditNote($invoice->fresh(), 120));

        $this->assertEquals(['20' => 100.0], $this->linesByRate($document->xml));
        $this->assertSame(20.0, $this->amount($document->xml, 'TaxTotalAmount'));
    }
}
