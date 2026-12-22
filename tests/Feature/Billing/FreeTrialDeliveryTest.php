<?php

namespace Tests\Feature\Billing;

use App\Addons\Freetrial\DTO\FreetrialDTO;
use App\Addons\Freetrial\Models\FreetrialConfig;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\FakeFreetrialConfig;
use Tests\Fixtures\FakeFreetrialDTO;
use Tests\TestCase;

class FreeTrialDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIG_ID = 41;

    protected function setUp(): void
    {
        parent::setUp();
        // The free trial addon is not installed with the core: its two classes the core reads are stood in for.
        if (! class_exists(FreetrialConfig::class)) {
            class_alias(FakeFreetrialConfig::class, FreetrialConfig::class);
            class_alias(FakeFreetrialDTO::class, FreetrialDTO::class);
        }
    }

    public function test_the_scheduled_delivery_delivers_a_free_trial_on_an_issued_invoice_at_its_first_run(): void
    {
        $this->freezeSecond();
        $line = $this->paidFreeTrialLine();
        $this->assertTrue($line->invoice->isElectronicallyLocked());

        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertNotNull($line->fresh()->delivered_at);
        $service = Service::where('customer_id', $line->invoice->customer_id)->sole();
        $this->assertSame((string) $service->id, $line->fresh()->getMetadata('services'));
        $this->assertSame('active', $service->status);
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $service->trial_ends_at?->toDateTimeString());
        $this->assertSame(now()->addDays(7)->toDateTimeString(), $service->expires_at?->toDateTimeString());
        $this->assertSame((string) self::CONFIG_ID, $service->getMetadata('free_trial_config'));
        $this->assertSame('trial', $service->getMetadata('free_trial_type'));
        $this->assertLineAmounts(0, 0, 0, 0, $line);
    }

    public function test_delivering_a_free_trial_keeps_the_line_at_the_amounts_of_its_invoice(): void
    {
        $line = $this->paidFreeTrialLine();
        // An invoice paid before invoices were issued carries no issue date: its lines can still be written.
        Invoice::whereKey($line->invoice_id)->toBase()->update(['issued_at' => null]);
        $line = InvoiceItem::findOrFail($line->id);
        $this->assertFalse($line->invoice->isElectronicallyLocked());

        $this->assertTrue($line->tryDeliver());

        $this->assertLineAmounts(0, 0, 0, 0, $line);
        $this->assertEqualsWithDelta(0, (float) $line->invoice->fresh()->total, 0.001);
    }

    private function paidFreeTrialLine(): InvoiceItem
    {
        new FakeFreetrialConfig(self::CONFIG_ID, $this->createProductModel('active', 1, ['monthly' => 100, 'setup_monthly' => 10]));
        $invoice = Invoice::create([
            'customer_id' => Customer::factory()->create(['country' => 'DE'])->id,
            'due_date' => now()->addDays(7),
            'total' => 0,
            'subtotal' => 0,
            'tax' => 0,
            'setupfees' => 0,
            'currency' => 'USD',
            'status' => 'pending',
            'notes' => 'Free trial',
            'paymethod' => 'none',
            'invoice_number' => Invoice::generateInvoiceNumber(),
        ]);
        $line = $invoice->items()->create([
            'quantity' => 1,
            'name' => 'Free trial',
            'description' => 'Free trial',
            'unit_price_ht' => 0,
            'unit_price_ttc' => 0,
            'unit_setup_ht' => 0,
            'unit_setup_ttc' => 0,
            'related_id' => self::CONFIG_ID,
            'type' => 'free_trial',
            'data' => ['billing' => 'monthly'],
        ]);
        $invoice->complete();

        return InvoiceItem::findOrFail($line->id);
    }

    private function assertLineAmounts(float $priceHt, float $priceTtc, float $setupHt, float $setupTtc, InvoiceItem $line): void
    {
        $stored = $line->fresh();
        $this->assertEqualsWithDelta($priceHt, (float) $stored->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta($priceTtc, (float) $stored->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta($setupHt, (float) $stored->unit_setup_ht, 0.001);
        $this->assertEqualsWithDelta($setupTtc, (float) $stored->unit_setup_ttc, 0.001);
    }
}
