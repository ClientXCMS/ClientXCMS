<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Services\Billing\InvoiceService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The database can ask for a payment to be written again when another one is written at the same time. */
class SettlementRetryTest extends TestCase
{
    use RefreshDatabase;

    // A transaction is only played again when no other one surrounds it.
    protected array $connectionsToTransact = [];

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    public static function payments(): array
    {
        $gateway = fn (Invoice $invoice) => $invoice->fill(['paymethod' => 'stripe', 'external_id' => 'pi_'.$invoice->id])->complete();
        $balance = fn (Invoice $invoice) => $invoice->addBalance(12);
        $locked = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';
        $changed = "SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'customers'";

        return [
            'gateway, row locked' => [$gateway, $locked, 'stripe', 50.0],
            'gateway, row changed' => [$gateway, $changed, 'stripe', 50.0],
            'balance, row locked' => [$balance, $locked, 'balance', 38.0],
            'balance, row changed' => [$balance, $changed, 'balance', 38.0],
        ];
    }

    #[DataProvider('payments')]
    public function test_a_payment_written_at_the_same_time_as_another_one_is_written_once(callable $pay, string $error, string $paymethod, float $balance): void
    {
        Event::fake([InvoiceCompleted::class]);
        collect(['invoices', 'invoice_sequences'])->each(fn (string $table) => DB::table($table)->delete());
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA, 'store_currency' => 'EUR', 'allow_add_balance_to_invoices' => 'true']);
        $invoice = Invoice::factory()->create([
            'customer_id' => Customer::factory()->create(['balance' => 50])->id,
            'status' => Invoice::STATUS_PENDING,
            'invoice_number' => Invoice::generateInvoiceNumber(),
            'currency' => 'EUR',
            'total' => 12,
            'subtotal' => 12,
            'tax' => 0,
            'balance' => 0,
        ])->fresh();
        $refused = 0;
        DB::listen(function (QueryExecuted $query) use (&$refused, $error) {
            if ($refused < 2 && str_starts_with($query->sql, 'update `invoice_sequences`')) {
                $refused++;
                throw new \PDOException($error);
            }
        });

        $pay($invoice);

        $stored = $invoice->fresh();
        $this->assertSame([2, Invoice::STATUS_PAID, $paymethod], [$refused, $stored->status, $stored->paymethod]);
        $this->assertStringEndsWith('-0001', $stored->invoice_number);
        $this->assertSame([$balance, $balance], [(float) $stored->customer->balance, (float) $invoice->customer->balance]);
        $this->assertSame(1, $invoice->logs()->where('status', InvoiceLog::PAID_INVOICE)->count());
        Event::assertDispatchedTimes(InvoiceCompleted::class, 1);
    }
}
