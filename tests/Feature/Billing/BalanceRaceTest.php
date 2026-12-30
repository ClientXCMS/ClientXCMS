<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BalanceRaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_try_deduct_balance_succeeds_with_sufficient_funds(): void
    {
        $customer = Customer::factory()->create(['balance' => 200]);
        $this->assertTrue($customer->tryDeductBalance(150));
        $this->assertEqualsWithDelta(50, $customer->fresh()->balance, 0.001);
    }

    public function test_try_deduct_balance_rejects_insufficient_funds(): void
    {
        $customer = Customer::factory()->create(['balance' => 100]);
        $this->assertFalse($customer->tryDeductBalance(150));
        $this->assertEqualsWithDelta(100, $customer->fresh()->balance, 0.001, 'Balance must stay unchanged when debit is refused');
    }

    public function test_try_deduct_balance_is_race_safe(): void
    {
        // Simulate two parallel debit attempts on the same row by querying
        // through TWO independent model instances pointing at the same id.
        $row = Customer::factory()->create(['balance' => 200]);
        $a = Customer::find($row->id);
        $b = Customer::find($row->id);

        $okA = $a->tryDeductBalance(150);
        $okB = $b->tryDeductBalance(150);

        $this->assertTrue($okA, 'first debit must succeed');
        $this->assertFalse($okB, 'second debit on the same row must fail because the atomic UPDATE WHERE balance >= 150 no longer matches');
        $this->assertEqualsWithDelta(50, $row->fresh()->balance, 0.001, 'Final balance must equal 200 - 150, not 200 - 300');
    }

    public function test_try_deduct_balance_refuses_zero_or_negative(): void
    {
        $customer = Customer::factory()->create(['balance' => 100]);
        $this->assertFalse($customer->tryDeductBalance(0));
        $this->assertFalse($customer->tryDeductBalance(-10));
        $this->assertEqualsWithDelta(100, $customer->fresh()->balance, 0.001);
    }

    #[TestWith([500.0])]
    #[TestWith([150.0])]
    public function test_two_returns_at_once_debit_the_balance_once(float $balance): void
    {
        Event::fake([InvoiceCompleted::class]);
        $invoice = $this->invoiceOf(100.0, $balance);
        [$first, $second] = [Invoice::find($invoice->id), Invoice::find($invoice->id)];

        $this->payWithBalance($first);
        $this->payWithBalance($second);

        $this->assertSame([Invoice::STATUS_PAID, $balance - 100.0], $this->settlement($invoice));
        Event::assertDispatchedTimes(InvoiceCompleted::class, 1);
    }

    public function test_an_invoice_closed_meanwhile_is_not_paid_with_the_balance(): void
    {
        $invoice = $this->invoiceOf(100.0, 500.0);
        $opened = Invoice::find($invoice->id);
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_CANCELLED]);

        $this->payWithBalance($opened);

        $this->assertSame([Invoice::STATUS_CANCELLED, 500.0], $this->settlement($invoice));
    }

    public function test_a_balance_too_low_fails_the_invoice_and_takes_nothing(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma']);
        $invoice = $this->invoiceOf(100.0, 99.99);
        $numbers = DB::table('invoice_sequences')->get()->toArray();

        $this->payWithBalance($invoice);

        $this->assertSame([Invoice::STATUS_FAILED, 99.99], $this->settlement($invoice));
        $this->assertEquals($numbers, DB::table('invoice_sequences')->get()->toArray());
    }

    public function test_two_instalments_at_once_are_both_counted_to_the_cent(): void
    {
        $invoice = $this->invoiceOf(100.0, 500.0);
        [$first, $second, $third] = [Invoice::find($invoice->id), Invoice::find($invoice->id), Invoice::find($invoice->id)];

        $this->assertTrue($first->addBalance(33.33));
        $this->assertTrue($second->addBalance(33.33));
        $this->assertSame([66.66, 33.34, 433.34], [(float) $invoice->fresh()->balance, (float) $invoice->fresh()->total, $this->settlement($invoice)[1]]);

        $this->assertTrue($third->addBalance(60));
        $this->assertSame([Invoice::STATUS_PAID, 400.0], $this->settlement($invoice));
        $this->assertSame(Invoice::STATUS_PAID, $third->status);
    }

    public function test_the_balance_is_kept_when_the_invoice_cannot_be_settled(): void
    {
        $invoice = $this->invoiceOf(100.0, 500.0);
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed) {
            if ($armed && str_starts_with($query->sql, 'update `invoices`') && in_array(Invoice::STATUS_PAID, $query->bindings, true)) {
                throw new \RuntimeException('The database stopped here');
            }
        });

        try {
            $this->payWithBalance($invoice->fresh());
            $this->fail('the error reaches the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('The database stopped here', $e->getMessage());
        }
        $armed = false;

        $this->assertSame([Invoice::STATUS_PENDING, 500.0], $this->settlement($invoice));
        $this->assertSame(0, ActionLog::where('action', ActionLog::BALANCE_CHANGED)->count());
    }

    public function test_the_history_tells_what_each_debit_took(): void
    {
        $row = Customer::factory()->create(['balance' => 200]);
        [$first, $second] = [Customer::find($row->id), Customer::find($row->id)];

        $first->tryDeductBalance(50, 'first');
        $second->tryDeductBalance(30, 'second');

        $entries = ActionLog::where('action', ActionLog::BALANCE_CHANGED)->orderBy('id')->with('entries')->get()->flatMap->entries;
        $this->assertSame([[200.0, 150.0], [150.0, 120.0]], $entries->map(fn ($entry) => [(float) $entry->old_value, (float) $entry->new_value])->all());
    }

    private function payWithBalance(Invoice $invoice): void
    {
        Gateway::where('uuid', 'balance')->sole()->processPayment($invoice, new Request);
    }

    /** @return array{0: string, 1: float} the state of the invoice and what the customer has left */
    private function settlement(Invoice $invoice): array
    {
        return [$invoice->fresh()->status, (float) Customer::whereKey($invoice->customer_id)->value('balance')];
    }

    private function invoiceOf(float $price, float $balance): Invoice
    {
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        $invoice = Invoice::factory()->create(['customer_id' => Customer::factory()->create(['balance' => $balance])->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'EUR', 'paymethod' => 'balance']);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'unit_price_ht' => $price, 'unit_price_ttc' => $price, 'quantity' => 1]);
        $invoice->fresh()->recalculate();

        return $invoice->fresh();
    }
}
