<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class IssuedInvoiceAmountsTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    public function test_a_paid_invoice_keeps_its_amounts_when_the_rate_of_its_customer_changes(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->save();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null]);
        $customer = Customer::factory()->create(['country' => 'DE']);
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING]);
        $invoice->items()->delete();
        $invoice->items()->create([
            'name' => 'Item', 'description' => 'Item', 'quantity' => 1, 'type' => 'custom_item', 'related_id' => 0, 'data' => [],
            'unit_price_ht' => 100, 'unit_price_ttc' => 119, 'unit_setup_ht' => 10, 'unit_setup_ttc' => 11.9,
        ]);
        $invoice->unsetRelation('items');
        $invoice->recalculate();
        $invoice->forceFill(['status' => Invoice::STATUS_PAID, 'paid_at' => now(), 'issued_at' => now()])->saveQuietly();
        $paid = $this->amounts($invoice);
        $this->assertEquals(['subtotal' => 110, 'tax' => 20.9, 'total' => 130.9, 'setupfees' => 10], $paid['invoice']);
        $this->assertEquals([['unit_price_ht' => 100, 'unit_price_ttc' => 119, 'unit_setup_ht' => 10, 'unit_setup_ttc' => 11.9, 'vat_rate' => 19]], $paid['items']);

        $customer->update(['country' => 'BE']);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => 21]);
        try {
            Invoice::find($invoice->id)->recalculate();
        } catch (\LogicException) {
        }

        $this->assertEquals($paid, $this->amounts($invoice));
    }

    private function amounts(Invoice $invoice): array
    {
        $fresh = Invoice::with('items')->find($invoice->id);

        return [
            'invoice' => array_map('floatval', $fresh->only(['subtotal', 'tax', 'total', 'setupfees'])),
            'items' => $fresh->items->map(fn ($item) => array_map('floatval', $item->only(['unit_price_ht', 'unit_price_ttc', 'unit_setup_ht', 'unit_setup_ttc', 'vat_rate'])))->all(),
        ];
    }
}
