<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Billing\FacturXRenderer;
use horstoeko\zugferd\ZugferdDocumentPdfReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class FacturXRendererTest extends TestCase
{
    use RefreshDatabase;

    private function issuedInvoice(): Invoice
    {
        $customer = Customer::factory()->create();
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
                'buyer' => ['legal_name' => 'Client SARL', 'address' => $address],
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
}
