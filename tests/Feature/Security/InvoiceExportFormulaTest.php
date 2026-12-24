<?php

namespace Tests\Feature\Security;

use App\Models\Billing\Invoice;
use App\Services\InvoiceExporterService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class InvoiceExportFormulaTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(string $firstname, string $address, float $total = 40): Collection
    {
        $customer = $this->createCustomerModel();
        $customer->update(['firstname' => $firstname, 'lastname' => 'Test']);
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'total' => $total, 'notes' => '@SUM(1+1)']);
        $invoice->forceFill(['billing_address' => ['address' => $address] + $customer->generateBillingAddress()])->save();

        return Invoice::with('customer')->whereKey($invoice->id)->get();
    }

    private function export(Collection $invoices, string $format): string
    {
        return InvoiceExporterService::exportInvoices($invoices, $format);
    }

    public function test_the_xlsx_export_stores_customer_data_as_text(): void
    {
        $path = $this->export($this->invoice('=HYPERLINK("https://evil.example","Open")&"', '=1+1', -12.5), 'xlsx');
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        foreach ($sheet->getRowIterator(2, 2)->current()->getCellIterator() as $cell) {
            $this->assertNotSame(DataType::TYPE_FORMULA, $cell->getDataType(), $cell->getCoordinate());
        }
        $this->assertStringStartsWith('=HYPERLINK("https://evil.example"', $sheet->getCell('B2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('E2')->getDataType());
        $this->assertEquals(-12.5, $sheet->getCell('E2')->getValue());
    }

    public function test_the_csv_export_neutralizes_formulas(): void
    {
        $path = $this->export($this->invoice('=HYPERLINK("https://evil.example","Open")&"', 'Rue x;=1+1;', -12.5), 'csv');
        $file = fopen($path, 'r');
        fgetcsv($file, escape: '');
        $row = fgetcsv($file, escape: '');
        fclose($file);
        unlink($path);

        $this->assertSame('\'=HYPERLINK("https://evil.example","Open")&" Test', $row[1]);
        $this->assertStringStartsWith("'=", $row[2]);
        $this->assertStringContainsString("Rue x;'=1+1;", $row[2]);
        $this->assertEquals(-12.5, $row[4]);
        $this->assertTrue(is_numeric($row[4]));
        $this->assertSame("'@SUM(1+1)", $row[10]);
    }

    public function test_the_csv_export_sees_a_formula_after_invisible_or_as_full_width_characters(): void
    {
        foreach (["\u{00A0}=1+1", "\u{FEFF}=1+1", "\u{FF1D}1+1", "\u{00A0} \u{FF20}SUM(1)"] as $value) {
            $path = $this->export($this->invoice($value, '1 rue A'), 'csv');
            $content = file_get_contents($path);
            unlink($path);
            $this->assertStringContainsString("'".$value, $content);
        }
    }

    public function test_a_backslash_does_not_open_a_new_csv_column(): void
    {
        $path = $this->export($this->invoice('a\\",=1+1', '12 rue de l\'Est, bte -2'), 'csv');
        $content = file_get_contents($path);
        unlink($path);

        $this->assertStringContainsString('"a\\"",=1+1 Test"', $content);
        $this->assertStringContainsString('12 rue de l\'Est, bte -2', $content);
    }
}
