<?php

namespace Tests\Unit\Services\Billing;

use App\Models\Billing\Invoice;
use App\Services\Billing\InvoiceSequenceService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoiceSequenceServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_sequence_increments_monotonically(): void
    {
        $a = InvoiceSequenceService::nextNumber('2026-05');
        $b = InvoiceSequenceService::nextNumber('2026-05');
        $c = InvoiceSequenceService::nextNumber('2026-05');

        $this->assertStringEndsWith('-0001', $a);
        $this->assertStringEndsWith('-0002', $b);
        $this->assertStringEndsWith('-0003', $c);
    }

    public function test_sequence_resets_per_month(): void
    {
        $may = InvoiceSequenceService::nextNumber('2026-05');
        $jun = InvoiceSequenceService::nextNumber('2026-06');

        $this->assertStringEndsWith('-0001', $may);
        $this->assertStringEndsWith('-0001', $jun);
        // Different month windows are tracked in separate counter rows.
        $this->assertNotSame($may, $jun);
    }

    public function test_bootstrap_continues_from_existing_legacy_invoices(): void
    {
        // Simulate a v2.15 installation that has 7 invoices already
        // numbered CTX-2026-05-0001 … CTX-2026-05-0007 without a row
        // in invoice_sequences.
        $prefix = setting('billing_invoice_prefix', 'CTX');
        $customer = \App\Models\Account\Customer::factory()->create();
        for ($i = 1; $i <= 7; $i++) {
            DB::table('invoices')->insert([
                'customer_id' => $customer->id,
                'currency' => 'EUR',
                'status' => 'paid',
                'invoice_number' => sprintf('%s-2026-05-%04d', $prefix, $i),
                'due_date' => now(),
                'total' => 0,
                'subtotal' => 0,
                'tax' => 0,
                'setupfees' => 0,
                'balance' => 0,
                'fees' => 0,
                'notes' => '',
                'paymethod' => 'none',
                'billing_address' => '{}',
                'uuid' => 'fixture-'.$i,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $next = InvoiceSequenceService::nextNumber('2026-05');
        $this->assertStringEndsWith('-0008', $next);
    }

    public function test_proforma_uses_a_distinct_counter(): void
    {
        // INVOICE billing type goes against the plain prefix.
        \App\Models\Admin\Setting::updateSettings(['billing_mode' => 'invoice']);
        $invoice = InvoiceSequenceService::nextNumber('2026-05', true);
        $this->assertStringContainsString('-2026-05-0001', $invoice);

        // PRO_FORMA billing prepends "-PROFORMA" - separate counter.
        \App\Models\Admin\Setting::updateSettings(['billing_mode' => 'proforma']);
        $proforma = InvoiceSequenceService::nextNumber('2026-05', true);
        $this->assertStringContainsString('PROFORMA-2026-05-0001', $proforma);
    }

    public function test_parallel_calls_never_collide(): void
    {
        // We can't actually fork here, but we can validate that the
        // counter goes up by exactly 1 even across many calls.
        $numbers = [];
        for ($i = 0; $i < 25; $i++) {
            $numbers[] = InvoiceSequenceService::nextNumber('2026-05');
        }
        $this->assertSame(25, count(array_unique($numbers)));
    }

    public function test_two_numbers_taken_at_the_same_time_wait_for_each_other(): void
    {
        $first = InvoiceSequenceService::nextNumber('2026-05');
        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes) {
            if (str_contains($query->sql, '`invoice_sequences`') && ! str_starts_with($query->sql, 'select')) {
                $writes[] = $query->sql;
            }
        });

        $second = InvoiceSequenceService::nextNumber('2026-05');

        // An ignored insert only shares the sequence: two requests would then each wait for the other to change it.
        $this->assertStringContainsString('on duplicate key update', $writes[0]);
        $this->assertSame([1, 2], array_map(fn (string $number) => (int) substr($number, -4), [$first, $second]));
    }

    public function test_a_sequence_in_use_is_never_counted_again_from_the_invoices(): void
    {
        InvoiceSequenceService::nextNumber('2026-05');
        $prefix = DB::table('invoice_sequences')->value('prefix');
        DB::table('invoice_sequences')->update(['last_number' => 40]);
        Invoice::factory()->create(['customer_id' => $this->createCustomerModel()->id, 'invoice_number' => $prefix.'-2026-05-0007']);

        $this->assertStringEndsWith('-0041', InvoiceSequenceService::nextNumber('2026-05'));
        $this->assertSame([41], DB::table('invoice_sequences')->pluck('last_number')->map(intval(...))->all());
    }

    public function test_the_number_of_an_invoice_given_up_goes_to_the_next_one(): void
    {
        InvoiceSequenceService::nextNumber('2026-05');
        rescue(fn () => DB::transaction(function () {
            $this->assertStringEndsWith('-0002', InvoiceSequenceService::nextNumber('2026-05'));
            throw new \RuntimeException('Given up');
        }), report: false);

        $this->assertStringEndsWith('-0002', InvoiceSequenceService::nextNumber('2026-05'));
    }
}
