<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class InvoiceCompleteRaceTest extends TestCase
{
    use RefreshDatabase;

    private function pendingInvoice(): Invoice
    {
        $customer = Customer::factory()->create();

        return Invoice::create([
            'customer_id' => $customer->id,
            'status' => 'pending',
            'total' => 100,
            'subtotal' => 100,
            'tax' => 0,
            'setupfees' => 0,
            'notes' => '',
            'currency' => 'EUR',
            'due_date' => now()->addDays(7),
        ]);
    }

    public function test_complete_fires_event_only_once_under_race(): void
    {
        Event::fake([InvoiceCompleted::class]);
        $row = $this->pendingInvoice();

        // Two independent in-memory copies of the same invoice id, both
        // believing the row is still pending. This models two parallel
        // webhook handlers landing at the same instant.
        $a = Invoice::find($row->id);
        $b = Invoice::find($row->id);
        $a->complete();
        $b->complete();

        Event::assertDispatchedTimes(InvoiceCompleted::class, 1);
        $this->assertSame(Invoice::STATUS_PAID, $row->fresh()->status);
    }

    public function test_complete_keeps_existing_idempotent_short_circuit(): void
    {
        Event::fake([InvoiceCompleted::class]);
        $invoice = $this->pendingInvoice();
        $invoice->complete();
        $invoice->refresh();
        $invoice->complete();

        Event::assertDispatchedTimes(InvoiceCompleted::class, 1, 'second complete() on the same model instance must short-circuit before re-firing the event');
    }

    public function test_a_payment_tells_whether_it_paid_the_invoice(): void
    {
        $row = $this->pendingInvoice();
        $pay = fn (string $payment, string $gateway = 'stripe') => Invoice::find($row->id)->fill(['paymethod' => $gateway, 'external_id' => $payment])->complete();
        $waiting = Invoice::find($row->id)->fill(['paymethod' => 'stripe', 'external_id' => 'pi_2']);

        $this->assertSame([true, true], [$pay('pi_1'), $pay('pi_1')]);
        $this->assertSame([false, false, false], [$pay('pi_2'), $pay('pi_1', 'mollie'), $waiting->complete()]);
        $this->assertSame([Invoice::STATUS_PAID, 'pi_1'], array_values($row->fresh()->only('status', 'external_id')));

        $byStaff = $this->pendingInvoice()->fill(['external_id' => 'page_1']);
        $byStaff->save();
        $this->assertSame([true, true], [$byStaff->complete(false, allowClosed: true), $byStaff->complete(false, allowClosed: true)]);
    }

    public function test_a_payment_without_a_reference_tells_whether_the_invoice_is_paid(): void
    {
        $invoice = $this->pendingInvoice();
        $this->assertSame([true, true], [$invoice->complete(), $invoice->complete()]);

        $closed = $this->pendingInvoice();
        $closed->cancel();
        $this->assertFalse($closed->complete());
    }

    public function test_two_payments_at_once_take_one_invoice_number(): void
    {
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);
        $row = $this->pendingInvoice();
        [$first, $second] = [Invoice::find($row->id), Invoice::find($row->id)];

        $first->complete();
        $second->complete();

        $this->assertStringEndsWith('-0001', $row->fresh()->invoice_number);
        $this->assertStringEndsWith('-0002', Invoice::generateInvoiceNumber($row->created_at->format('Y-m'), false));
    }
}
