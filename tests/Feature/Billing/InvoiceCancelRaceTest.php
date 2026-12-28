<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCancelled;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvoiceCancelRaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Customer::factory()->create();
    }

    private function invoice(string $status = Invoice::STATUS_PENDING): Invoice
    {
        $invoice = Invoice::factory()->create(['status' => $status, 'currency' => 'EUR', 'subtotal' => 20, 'tax' => 0, 'total' => 20, 'paid_at' => $status === Invoice::STATUS_PAID ? now() : null]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

        return $invoice->fresh();
    }

    private function cancellations(Invoice $invoice): int
    {
        return $invoice->logs()->where('status', InvoiceLog::CANCEL_INVOICE)->count();
    }

    /** Two copies of the same invoice: one is paid or refunded while the other waits to be cancelled. */
    #[TestWith([Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    public function test_an_invoice_paid_or_refunded_since_it_was_read_is_not_cancelled(string $status): void
    {
        Event::fake([InvoiceCancelled::class]);
        $read = $this->invoice();
        Invoice::whereKey($read->id)->update(['status' => $status, 'paid_at' => now()]);

        $read->cancel();

        $this->assertSame($status, $read->fresh()->status);
        $this->assertSame($status, $read->status, 'the caller sees the state that was kept');
        $this->assertNull($read->items()->sole()->cancelled_at, 'the line can still be delivered');
        $this->assertSame(0, $this->cancellations($read));
        Event::assertNotDispatched(InvoiceCancelled::class);
    }

    #[TestWith([Invoice::STATUS_PENDING, Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])]
    #[TestWith([Invoice::STATUS_PAID, Invoice::STATUS_PAID])]
    public function test_an_invoice_still_open_or_known_as_paid_is_cancelled(string $read, string $stored): void
    {
        Event::fake([InvoiceCancelled::class]);
        $invoice = $this->invoice($read);
        Invoice::whereKey($invoice->id)->update(['status' => $stored]);

        $invoice->cancel();

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertNotNull($invoice->items()->sole()->cancelled_at);
        $this->assertSame(1, $this->cancellations($invoice));
        Event::assertDispatchedTimes(InvoiceCancelled::class, 1);
    }

    public function test_an_invoice_cancelled_twice_at_once_is_cancelled_once(): void
    {
        Event::fake([InvoiceCancelled::class]);
        $first = $this->invoice();
        $second = Invoice::find($first->id);

        $first->cancel();
        $second->cancel();

        $this->assertSame(Invoice::STATUS_CANCELLED, $second->status);
        $this->assertSame(1, $this->cancellations($first));
        Event::assertDispatchedTimes(InvoiceCancelled::class, 1);
    }

    public function test_the_state_is_read_under_a_lock(): void
    {
        $invoice = $this->invoice();
        $steps = [];
        DB::listen(function ($query) use (&$steps) {
            if (str_contains($query->sql, 'from `invoices`') || str_starts_with($query->sql, 'update `invoices`')) {
                $steps[] = str_contains($query->sql, 'for update') ? 'lock' : 'other';
            }
        });

        $invoice->cancel();

        $this->assertSame('lock', $steps[0] ?? null, 'a payment confirmed at the same time waits, or is seen');
    }

    public function test_the_form_of_the_team_does_not_cancel_an_invoice_paid_since_it_was_read(): void
    {
        $invoice = $this->invoice();
        $form = ['status' => Invoice::STATUS_CANCELLED, 'notes' => 'Note', 'paymethod' => 'none', 'fees' => 0, 'tax' => 0, 'currency' => 'EUR', 'due_date' => now()->addWeek()->toDateString(), 'paid_at' => null, 'balance' => 0];
        $admin = $this->createAdminWithPermissions(['admin.manage_invoices', 'admin.show_invoices']);
        $paid = false;
        Invoice::retrieved(function (Invoice $read) use ($invoice, &$paid) {
            if (! $paid && $read->is($invoice)) {
                $paid = true;
                Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
            }
        });

        $this->actingAs($admin, 'admin')->put(route('admin.invoices.update', $invoice), $form)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($paid);
        $stored = $invoice->fresh();
        $this->assertSame(Invoice::STATUS_PAID, $stored->status);
        $this->assertNotNull($stored->paid_at);
    }
}
