<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\Invoice;
use App\Services\InvoiceExporterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvoiceExportSizeTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invoice = Invoice::factory()->create(['customer_id' => $this->createCustomerModel()->id]);
    }

    public function test_an_export_past_the_limit_of_its_format_is_refused_with_a_message(): void
    {
        $this->reach(InvoiceExporterService::MAX_INVOICES['pdf'] + 1);

        $this->export('pdf')->assertUnprocessable()->assertJsonValidationErrors(['date_from' => $this->message('pdf')]);
        $this->export('csv')->assertOk()->assertDownload();
        $this->export('pdf', ['date_from' => now()->addDay()->toDateString(), 'date_to' => now()->addDays(2)->toDateString()])->assertNotFound();

        $this->reach(InvoiceExporterService::MAX_INVOICES['csv'] + 1);

        $this->export('csv')->assertUnprocessable()->assertJsonValidationErrors(['date_from' => $this->message('csv')]);
        $this->export('xlsx')->assertUnprocessable()->assertJsonValidationErrors(['date_from' => $this->message('xlsx')]);
    }

    public function test_the_administration_says_that_an_export_is_too_large(): void
    {
        $this->reach(InvoiceExporterService::MAX_INVOICES['pdf'] + 1);

        $this->actingAs($this->createAdminWithPermissions(['admin.export_invoices']), 'admin')
            ->from(route('admin.invoices.index'))
            ->post(route('admin.invoices.export'), ['format' => 'pdf'])
            ->assertRedirect(route('admin.invoices.index'))
            ->assertSessionHas('error', $this->message('pdf'));
    }

    private function message(string $format): string
    {
        return __('admin.invoices.export.too_many', ['max' => InvoiceExporterService::MAX_INVOICES[$format]]);
    }

    private function export(string $format, array $filters = [])
    {
        return $this->performAction('POST', "/api/application/invoices/{$this->invoice->id}/export", ['invoices:index'], ['format' => $format] + $filters);
    }

    private function reach(int $total): void
    {
        $row = ['external_id' => null] + array_diff_key((array) DB::table('invoices')->find($this->invoice->id), ['id' => 0]);
        for ($number = Invoice::count(); $number < $total; $number += count($rows)) {
            $rows = array_map(fn (int $i) => ['uuid' => (string) Str::uuid(), 'invoice_number' => "SIZE-{$i}"] + $row, range($number, min($number + 500, $total) - 1));
            DB::table('invoices')->insert($rows);
        }
    }
}
