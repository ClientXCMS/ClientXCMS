<?php

namespace Tests\Feature\Security;

use App\Events\Core\Invoice\InvoiceCreated;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Services\Account\GdprExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class DraftInvoicePdfTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    private const LINE = ['name' => 'Line', 'description' => 'x', 'quantity' => 1, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'custom_item', 'related_id' => 0, 'data' => []];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        setting()->set('api_client_enabled', true);
    }

    private function invoice(Customer $customer, string $status): Invoice
    {
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id, 'status' => $status, 'subtotal' => 40, 'total' => 40, 'invoice_number' => 'CTX-'.$status,
        ]);
        $invoice->items()->create(self::LINE + ['unit_price_ht' => 40, 'unit_price_ttc' => 40]);

        return $invoice;
    }

    public function test_a_customer_does_not_get_the_pdf_of_a_draft(): void
    {
        $customer = $this->createCustomerModel();
        $draft = $this->invoice($customer, Invoice::STATUS_DRAFT);
        $pending = $this->invoice($customer, Invoice::STATUS_PENDING);
        $web = $this->actingAs($customer, 'web');

        foreach (['pdf', 'download'] as $action) {
            $web->get('/client/invoices/'.$draft->id.'/'.$action)->assertNotFound();
            $web->get('/client/invoices/'.$pending->id.'/'.$action)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
        $this->assertFalse(Storage::disk('local')->exists($draft->getPdfPath()));

        Sanctum::actingAs($customer, ['client-api']);
        foreach (['pdf', 'download'] as $action) {
            $this->get('/api/client/invoices/'.$draft->id.'/'.$action)->assertNotFound();
            $this->get('/api/client/invoices/'.$pending->id.'/'.$action)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
    }

    public function test_the_data_export_of_a_customer_leaves_the_drafts_out(): void
    {
        $customer = $this->createCustomerModel();
        $this->invoice($customer, Invoice::STATUS_DRAFT);
        $pending = $this->invoice($customer, Invoice::STATUS_PENDING);

        $path = storage_path('app/'.(new GdprExportService)->buildArchive($customer));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path));
        $listed = json_decode($zip->getFromName('invoices.json'), true);
        $attached = [$zip->locateName('invoices/CTX-draft.pdf') !== false, $zip->locateName('invoices/CTX-pending.pdf') !== false];
        $zip->close();
        unlink($path);

        $this->assertSame([$pending->id], array_column($listed, 'id'));
        $this->assertSame([false, true], $attached);
    }

    public function test_the_pdf_made_from_a_draft_is_not_kept_for_the_issued_invoice(): void
    {
        Setting::updateSettings('billing_mode', 'invoice');
        $invoice = $this->invoice($this->createCustomerModel(), Invoice::STATUS_DRAFT);

        $invoice->download();
        $this->assertFalse(Storage::disk('local')->exists($invoice->getPdfPath()));

        // The staff can still store it, with the regenerate button or the PDF export.
        $invoice->generatePdf(true);
        $draft = Storage::disk('local')->get($invoice->getPdfPath());
        $this->assertNotEmpty($draft);

        $invoice->items()->create(self::LINE + ['unit_price_ht' => 360, 'unit_price_ttc' => 360]);
        $invoice->update(['subtotal' => 400, 'total' => 400, 'status' => Invoice::STATUS_PENDING]);
        event(new InvoiceCreated($invoice));
        $invoice = $invoice->fresh();
        $this->assertNotNull($invoice->issued_at);
        $this->assertNull($invoice->pdf_sha256);

        $invoice->download();
        $stored = Storage::disk('local')->get($invoice->getPdfPath());
        $this->assertNotSame($draft, $stored);
        $this->assertSame(hash('sha256', $stored), $invoice->fresh()->pdf_sha256);

        $invoice->fresh()->complete();
        $this->assertSame($stored, Storage::disk('local')->get($invoice->getPdfPath()));
    }
}
