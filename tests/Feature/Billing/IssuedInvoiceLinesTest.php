<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\CustomItem;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IssuedInvoiceLinesTest extends TestCase
{
    use RefreshDatabase;

    private const LINE = ['name' => 'Setup', 'description' => 'On site', 'quantity' => 1, 'unit_price_ht' => 10, 'unit_price_ttc' => 12, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
    }

    public static function writers(): array
    {
        return [
            'relation' => [fn (self $test, Invoice $invoice) => $invoice->items()->create(self::LINE + ['type' => 'service', 'related_id' => 0, 'data' => []])],
            'model' => [fn (self $test, Invoice $invoice) => InvoiceItem::create(self::LINE + ['invoice_id' => $invoice->id, 'type' => 'service', 'related_id' => 0, 'data' => []])],
            'custom line' => [fn (self $test, Invoice $invoice) => $invoice->addCustomProduct(self::LINE)],
            'product' => [fn (self $test, Invoice $invoice) => $invoice->addProduct($test->createProductModel(), self::LINE, ['billing' => 'monthly', 'options' => []])],
        ];
    }

    #[DataProvider('writers')]
    public function test_an_issued_invoice_accepts_no_new_line(\Closure $write): void
    {
        $invoice = $this->invoice(['issued_at' => now()]);

        $this->assertRefused($invoice, $write);
    }

    public function test_an_invoice_with_an_electronic_document_accepts_no_new_line(): void
    {
        $invoice = $this->invoice();
        $invoice->electronicDocuments()->create(['provider' => 'local', 'format' => 'factur-x', 'status' => 'generated', 'idempotency_key' => 'invoice-'.$invoice->id, 'payload_sha256' => str_repeat('a', 64)]);

        $this->assertRefused($invoice, self::writers()['relation'][0]);
    }

    #[DataProvider('writers')]
    public function test_a_draft_and_an_invoice_not_issued_yet_accept_a_new_line(\Closure $write): void
    {
        foreach ([InvoiceService::createFreshInvoice(Customer::factory()->create()->id, 'USD', 'Draft'), $this->invoice()] as $invoice) {
            $write($this, $invoice);

            $this->assertSame(1, $invoice->items()->count(), $invoice->status);
        }
    }

    private function assertRefused(Invoice $invoice, \Closure $write): void
    {
        try {
            $write($this, $invoice);
            $this->fail('The line was added to an issued invoice.');
        } catch (\LogicException $e) {
            $this->assertSame('An issued invoice is immutable; create a credit note instead.', $e->getMessage());
        }

        $stored = $invoice->fresh();
        $this->assertSame([0, 0, 0], [$stored->items()->count(), CustomItem::count(), $stored->logs()->where('status', InvoiceLog::ADD_LINE)->count()]);
        $this->assertSame([100.0, 20.0, 120.0], [(float) $stored->subtotal, (float) $stored->tax, (float) $stored->total]);
    }

    private function invoice(array $state = []): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => Customer::factory()->create()->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'USD']);
        $invoice->forceFill($state + ['subtotal' => 100, 'tax' => 20, 'total' => 120, 'issued_at' => null])->saveQuietly();

        return $invoice->fresh();
    }
}
