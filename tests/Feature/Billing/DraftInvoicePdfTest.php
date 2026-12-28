<?php

namespace Tests\Feature\Billing;

use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use App\Services\InvoiceExporterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DraftInvoicePdfTest extends TestCase
{
    use RefreshDatabase;

    private const EARLIER = '%PDF-earlier version';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake('local');
    }

    public function test_the_application_api_downloads_a_draft_without_keeping_its_pdf(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_DRAFT);

        $response = $this->download($invoice);

        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename='.$invoice->identifier().'.pdf', str_replace('"', '', $response->headers->get('Content-Disposition')));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        Storage::disk('local')->assertMissing($invoice->getPdfPath());
        $this->assertNull($invoice->fresh()->pdf_sha256);
    }

    public function test_a_draft_is_always_rendered_from_its_current_content(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_DRAFT);
        Storage::disk('local')->put($invoice->getPdfPath(), self::EARLIER);

        $this->assertNotSame(self::EARLIER, $this->download($invoice)->getContent());
        $this->assertNotSame(self::EARLIER, $invoice->invoiceOutput());
        $this->assertNotSame(self::EARLIER, $invoice->pdf()->getContent());
    }

    public function test_an_invoice_leaving_draft_does_not_reuse_the_pdf_of_the_draft(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_DRAFT);
        Storage::disk('local')->put($invoice->getPdfPath(), self::EARLIER);

        $invoice->update(['status' => Invoice::STATUS_PENDING]);

        Storage::disk('local')->assertMissing($invoice->getPdfPath());
        $this->assertStringStartsWith('%PDF-1', $this->download($invoice)->getContent());
        Storage::disk('local')->assertExists($invoice->getPdfPath());
    }

    public function test_the_pdf_of_an_issued_invoice_is_kept_as_it_is(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $invoice->issue();
        Storage::disk('local')->put($invoice->getPdfPath(), self::EARLIER);

        $this->assertSame(self::EARLIER, $this->download($invoice)->streamedContent());
        $invoice = $invoice->fresh();
        $invoice->update(['status' => Invoice::STATUS_DRAFT]);
        $this->assertSame(self::EARLIER, $invoice->invoiceOutput());
        $invoice->update(['status' => Invoice::STATUS_PENDING]);
        $this->assertSame(self::EARLIER, $invoice->fresh()->invoiceOutput());
    }

    public function test_the_archive_of_an_export_holds_the_current_content_of_a_draft(): void
    {
        // The export reads the files where they are, outside of the fake disk.
        Storage::forgetDisk('local');
        $invoice = $this->invoice(Invoice::STATUS_DRAFT, 'CTX-TEST-'.bin2hex(random_bytes(6)));
        Storage::disk('local')->put($invoice->getPdfPath(), self::EARLIER);
        $archive = null;
        try {
            $archive = InvoiceExporterService::exportInvoices(Invoice::whereKey($invoice->id)->get(), 'pdf');
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($archive));
            $this->assertSame(1, $zip->numFiles);
            $content = $zip->getFromIndex(0);
            $zip->close();
        } finally {
            Storage::disk('local')->delete($invoice->getPdfPath());
            @unlink((string) $archive);
        }

        $this->assertStringStartsWith('%PDF-1', $content);
    }

    private function invoice(string $status, string $number = 'CTX-2026-12-0001'): Invoice
    {
        return Invoice::factory()->create([
            'customer_id' => $this->createCustomerModel()->id, 'status' => $status,
            'invoice_number' => $number, 'subtotal' => 10, 'tax' => 0, 'total' => 10, 'currency' => 'EUR',
        ])->fresh();
    }

    private function download(Invoice $invoice): TestResponse
    {
        $token = $this->createAdminWithPermissions([Permission::SHOW_INVOICES])->createToken('t', ['invoices:show'])->plainTextToken;
        app('auth')->forgetGuards();

        return $this->withToken($token)->get('/api/application/invoices/'.$invoice->id.'/download')->assertOk();
    }
}
