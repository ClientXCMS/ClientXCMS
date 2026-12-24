<?php

namespace Tests\Feature\Console;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
}
