<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\EReportingEntry;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Billing\ElectronicProviderResolver;
use App\Services\Billing\EReportingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EReportingInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_credit_applied_to_an_invoice_does_not_lower_the_reported_sale(): void
    {
        $this->mock(ElectronicProviderResolver::class)->shouldReceive('forReporting')->andReturn('test');
        $invoice = Invoice::factory()->create([
            'customer_id' => Customer::factory()->create()->id, 'currency' => 'EUR',
            'subtotal' => 1500, 'tax' => 300, 'total' => 1800, 'balance' => 600,
        ]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => 1, 'unit_price_ht' => 1500, 'unit_price_ttc' => 1800, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 20]);
        $invoice->forceFill(['issued_at' => now()])->saveQuietly();

        app(EReportingService::class)->recordInvoice($invoice->fresh());

        $this->assertEqualsWithDelta(1500, (float) EReportingEntry::sum('amount_ht'), 0.001);
        $this->assertEqualsWithDelta(300, (float) EReportingEntry::sum('amount_tax'), 0.001);
    }

    public function test_the_reported_tax_of_the_lines_adds_up_to_the_tax_of_the_invoice(): void
    {
        $this->mock(ElectronicProviderResolver::class)->shouldReceive('forReporting')->andReturn('test');
        $invoice = Invoice::factory()->create(['customer_id' => Customer::factory()->create()->id, 'currency' => 'EUR', 'subtotal' => 3.3, 'tax' => 0.66, 'total' => 3.96]);
        InvoiceItem::factory()->count(10)->create(['invoice_id' => $invoice->id, 'unit_price_ht' => 0.33, 'unit_price_ttc' => 0.396, 'vat_rate' => 20]);
        $invoice->forceFill(['issued_at' => now()])->saveQuietly();

        app(EReportingService::class)->recordInvoice($invoice->fresh());

        $this->assertSame([3.3, 0.66], [round((float) EReportingEntry::sum('amount_ht'), 2), round((float) EReportingEntry::sum('amount_tax'), 2)]);
    }
}
