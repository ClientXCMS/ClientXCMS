<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The number written on an issued invoice is the one the customer and the accounts keep. */
class PaidInvoiceNumberTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(string $mode): Invoice
    {
        Setting::updateSettings(['billing_mode' => $mode, 'store_currency' => 'EUR', 'allow_add_balance_to_invoices' => 'true']);

        return Invoice::factory()->create([
            'customer_id' => Customer::factory()->create(['balance' => 50])->id,
            'status' => Invoice::STATUS_PENDING,
            'invoice_number' => Invoice::generateInvoiceNumber(),
            'currency' => 'EUR',
            'total' => 12,
            'subtotal' => 12,
            'tax' => 0,
            'balance' => 0,
        ])->fresh();
    }

    private function sequences(): array
    {
        return DB::table('invoice_sequences')->orderBy('prefix')->pluck('last_number', 'prefix')->all();
    }

    public static function payments(): array
    {
        return [
            'gateway' => [fn (Invoice $invoice) => $invoice->complete()],
            'staff' => [fn (Invoice $invoice) => $invoice->complete(true, true)],
            'balance' => [fn (Invoice $invoice) => $invoice->addBalance(12)],
        ];
    }

    #[DataProvider('payments')]
    public function test_an_issued_invoice_keeps_its_number_when_the_shop_moved_to_proforma(callable $pay): void
    {
        $invoice = $this->invoice(InvoiceService::INVOICE);
        $invoice->issue();
        [$number, $sequences] = [$invoice->invoice_number, $this->sequences()];
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);

        $pay($invoice->fresh());

        $this->assertSame([Invoice::STATUS_PAID, $number], [$invoice->fresh()->status, $invoice->fresh()->invoice_number]);
        $this->assertSame($sequences, $this->sequences());
    }

    public function test_an_invoice_numbered_before_issue_dates_existed_keeps_its_number(): void
    {
        $invoice = $this->invoice(InvoiceService::INVOICE);
        Invoice::whereKey($invoice->id)->update(['issued_at' => null]);
        [$number, $sequences] = [$invoice->invoice_number, $this->sequences()];
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);

        $invoice->fresh()->complete();

        $this->assertSame([Invoice::STATUS_PAID, $number], [$invoice->fresh()->status, $invoice->fresh()->invoice_number]);
        $this->assertSame($sequences, $this->sequences());
    }

    public function test_an_invoice_paid_again_after_a_failure_keeps_its_number(): void
    {
        $invoice = $this->invoice(InvoiceService::PRO_FORMA);
        $invoice->complete();
        [$number, $sequences] = [$invoice->fresh()->invoice_number, $this->sequences()];
        $this->assertStringNotContainsString('PROFORMA', $number);
        $invoice->fresh()->fail();

        $invoice->fresh()->complete(true, true);

        $this->assertSame([Invoice::STATUS_PAID, $number], [$invoice->fresh()->status, $invoice->fresh()->invoice_number]);
        $this->assertSame($sequences, $this->sequences());
    }

    public function test_an_invoice_issued_under_a_proforma_number_keeps_it(): void
    {
        $invoice = $this->invoice(InvoiceService::PRO_FORMA);
        $invoice->issue();
        $number = $invoice->invoice_number;

        $invoice->fresh()->complete();

        $this->assertSame([Invoice::STATUS_PAID, $number], [$invoice->fresh()->status, $invoice->fresh()->invoice_number]);
    }

    public static function modes(): array
    {
        return ['proforma' => [InvoiceService::PRO_FORMA], 'invoice' => [InvoiceService::INVOICE]];
    }

    #[DataProvider('modes')]
    public function test_a_proforma_takes_its_final_number_when_it_is_paid(string $mode): void
    {
        $invoice = $this->invoice(InvoiceService::PRO_FORMA);
        $this->assertStringContainsString('PROFORMA', $invoice->invoice_number);
        Setting::updateSettings(['billing_mode' => $mode]);

        $invoice->complete();

        $this->assertSame('CTX-'.$invoice->created_at->format('Y-m').'-0001', $invoice->fresh()->invoice_number);
        $this->assertNotNull($invoice->fresh()->issued_at);
    }
}
