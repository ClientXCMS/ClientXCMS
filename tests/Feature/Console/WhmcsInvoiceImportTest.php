<?php

namespace Tests\Feature\Console;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhmcsInvoiceImportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        DB::purge('migrate');
        parent::tearDown();
    }

    private function whmcs(array $tables): void
    {
        config()->set('database.connections.migrate', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('migrate');
        $connection = DB::connection('migrate');
        foreach ($tables + array_fill_keys(['tblclients', 'tblproducts', 'tblpaymethods', 'tblhosting', 'tblusers', 'tblservers', 'tblpricing'], []) as $table => $rows) {
            $connection->statement(sprintf('CREATE TABLE %s (%s)', $table, implode(', ', array_map(fn ($column) => "\"$column\"", array_keys($rows[0] ?? ['id' => null])))));
            $connection->table($table)->insert($rows);
        }
    }

    public function test_an_imported_line_has_no_setup_fees_whether_it_is_taxed_or_not(): void
    {
        $customer = Customer::factory()->create();
        $this->whmcs([
            'tblcurrencies' => [['id' => 1, 'code' => 'EUR', 'default' => 1]],
            'tblaccounts' => [['invoiceid' => 77, 'gateway' => 'paypal', 'transid' => 'TX-77', 'fees' => 0]],
            'tblinvoices' => [[
                'id' => 77, 'userid' => $customer->id, 'invoicenum' => 'WH-77', 'date' => '2024-03-01', 'duedate' => '2024-03-08',
                'datepaid' => '2024-03-02 10:00:00', 'date_cancelled' => '0000-00-00 00:00:00', 'date_refunded' => '0000-00-00 00:00:00',
                'subtotal' => 30, 'tax' => 4, 'total' => 34, 'status' => 'Paid', 'notes' => '',
            ]],
            'tblinvoiceitems' => [
                ['id' => 1, 'invoiceid' => 77, 'type' => '', 'relid' => 0, 'description' => 'Hosting', 'amount' => 20, 'taxed' => 1],
                ['id' => 2, 'invoiceid' => 77, 'type' => '', 'relid' => 0, 'description' => 'Domain', 'amount' => 10, 'taxed' => 0],
            ],
        ]);

        $this->artisan('clientxcms:whmcs-migrate', ['--invoices' => true, '--dbname' => ':memory:'])->expectsOutputToContain('Invoice 77 migrated');

        $invoice = Invoice::findOrFail(77);
        $lines = $invoice->items()->orderBy('id')->get();
        $this->assertSame(['Hosting', 'Domain'], $lines->pluck('description')->all());
        $this->assertSame([20.0, 10.0], $lines->pluck('unit_price_ht')->all());
        $this->assertSame([0.0, 0.0], $lines->pluck('unit_setup_ht')->all());
        $this->assertSame([0.0, 0.0], $lines->pluck('unit_setup_ttc')->all());
        $this->assertEquals($invoice->subtotal, $lines->sum(fn ($line) => $line->netAmount()));
        $this->assertSame([30.0, 4.0, 34.0], array_map('floatval', [$invoice->subtotal, $invoice->tax, $invoice->total]));
    }

    private function importInvoice(array $invoice, array $lines): Invoice
    {
        $this->whmcs([
            'tblcurrencies' => [['id' => 1, 'code' => 'EUR', 'default' => 1]],
            'tblaccounts' => [['invoiceid' => 78, 'gateway' => 'paypal', 'transid' => 'TX-78', 'fees' => 0]],
            'tblinvoices' => [$invoice + [
                'id' => 78, 'userid' => Customer::factory()->create(['country' => 'DE'])->id, 'invoicenum' => 'WH-78', 'date' => '2024-03-01', 'duedate' => '2024-03-08',
                'datepaid' => '2024-03-02 10:00:00', 'date_cancelled' => '0000-00-00 00:00:00', 'date_refunded' => '0000-00-00 00:00:00',
                'tax2' => 0, 'taxrate2' => 0, 'status' => 'Paid', 'notes' => '',
            ]],
            'tblinvoiceitems' => array_map(fn (array $line) => ['invoiceid' => 78, 'type' => '', 'relid' => 0, 'description' => 'Line', 'amount' => $line[0], 'taxed' => $line[1]], $lines),
        ]);
        $this->artisan('clientxcms:whmcs-migrate', ['--invoices' => true, '--dbname' => ':memory:'])->expectsOutputToContain('Invoice 78 migrated');

        return Invoice::findOrFail(78);
    }

    #[DataProvider('taxedInvoices')]
    public function test_the_lines_of_a_taxed_invoice_keep_their_amounts_without_and_with_tax(array $invoice, array $lines, array $expected): void
    {
        $imported = $this->importInvoice($invoice, $lines);

        $this->assertEquals($expected, $imported->items()->orderBy('id')->get()->map(fn ($line) => [$line->unit_price_ht, $line->unit_price_ttc, (float) $line->vat_rate])->all());
        $this->assertEquals($invoice['subtotal'], (float) $imported->subtotal);
        $this->assertEquals($invoice['tax'] + ($invoice['tax2'] ?? 0), (float) $imported->tax);
        $this->assertEqualsWithDelta((float) $imported->tax, array_sum($imported->lineTaxes()), 0.011);
        $this->assertEqualsWithDelta((float) $imported->subtotal, $imported->items->sum(fn ($line) => $line->netAmount()), 0.011);
    }

    public static function taxedInvoices(): array
    {
        return [
            'tax added to the amounts' => [['subtotal' => 30, 'tax' => 4, 'taxrate' => 20, 'total' => 34], [[20, 1], [10, 0]], [[20, 24, 20], [10, 10, 0]]],
            'tax included in the amounts' => [['subtotal' => 26.67, 'tax' => 3.33, 'taxrate' => 20, 'total' => 30], [[20, 1], [10, 0]], [[16.67, 20, 20], [10, 10, 0]]],
            'taxed discount' => [['subtotal' => 90, 'tax' => 18, 'taxrate' => 20, 'total' => 108], [[100, 1], [-10, 1]], [[100, 120, 20], [-10, -12, 20]]],
            'two taxes' => [['subtotal' => 100, 'tax' => 5, 'tax2' => 10, 'taxrate' => 5, 'taxrate2' => 10, 'total' => 115], [[100, 1]], [[100, 115, 15]]],
            'rate changed after the invoice' => [['subtotal' => 100, 'tax' => 19, 'taxrate' => 20, 'total' => 119], [[100, 1]], [[100, 119, 19]]],
            'no tax' => [['subtotal' => 30, 'tax' => 0, 'taxrate' => 0, 'total' => 30], [[20, 1], [10, 0]], [[20, 20, 0], [10, 10, 0]]],
        ];
    }
}
