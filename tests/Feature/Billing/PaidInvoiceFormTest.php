<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\ReadsInvoiceForm;
use Tests\TestCase;

class PaidInvoiceFormTest extends TestCase
{
    use ReadsInvoiceForm, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Customer::factory()->create(['balance' => 100]);
    }

    private function invoice(string $status): Invoice
    {
        $invoice = Invoice::factory()->create(['status' => $status, 'currency' => 'EUR', 'subtotal' => 20, 'tax' => 0, 'total' => 20, 'balance' => 0, 'notes' => 'Before', 'paid_at' => $status === Invoice::STATUS_PAID ? now() : null]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => 1, 'unit_price_ht' => 20, 'unit_price_ttc' => 20, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 0]);

        return $invoice->fresh();
    }

    private function send(Invoice $invoice, string $status, bool $api = false): TestResponse
    {
        $fields = ['status' => $status, 'notes' => 'After', 'paymethod' => 'balance', 'fees' => 0, 'tax' => 0, 'currency' => 'EUR', 'balance' => 0, 'due_date' => now()->addWeek()->toDateString(), 'paid_at' => $invoice->paid_at?->toDateTimeString()];

        return $api
            ? $this->performAction('POST', '/api/application/invoices/'.$invoice->id, ['*'], $fields)
            : $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), $fields);
    }

    private function assertKeptPaid(Invoice $invoice): void
    {
        $this->assertSame([Invoice::STATUS_PAID, 'Before'], array_values($invoice->fresh()->only('status', 'notes')));
        $this->assertFalse($invoice->fresh()->canPay(), 'the customer is not asked to pay it again');
    }

    /** What the customer paid once is not asked again, whichever way the state is sent. */
    #[TestWith([Invoice::STATUS_PENDING, false])]
    #[TestWith([Invoice::STATUS_FAILED, false])]
    #[TestWith([Invoice::STATUS_DRAFT, false])]
    #[TestWith([Invoice::STATUS_PENDING, true])]
    #[TestWith([Invoice::STATUS_FAILED, true])]
    #[TestWith([Invoice::STATUS_DRAFT, true])]
    public function test_a_paid_invoice_stays_paid(string $status, bool $api): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);

        $message = __('admin.invoices.paid_stays_paid', ['state' => Invoice::getStatuses()[$status]]);
        $this->send($invoice, $status, $api)->assertUnprocessable()->assertJsonValidationErrors(['status' => $message]);

        $this->assertKeptPaid($invoice);
    }

    /** The tab that holds the form is closed when the page comes back: the reason is read at the top. */
    public function test_the_team_reads_why_at_the_top_of_the_page(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);

        $this->send($invoice, Invoice::STATUS_PENDING);

        $this->assertSame(__('admin.invoices.paid_stays_paid', ['state' => __('global.states.pending')]), session('error'));
    }

    /** The form was opened before the payment, and the payment lands after the invoice was read. */
    public function test_a_payment_received_while_the_form_is_sent_is_kept(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $paid = false;
        DB::listen(function ($query) use ($invoice, &$paid) {
            if (! $paid && str_contains($query->sql, 'select * from `invoices`')) {
                $paid = true;
                Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
            }
        });

        $this->send($invoice, Invoice::STATUS_PENDING)->assertUnprocessable();

        $this->assertTrue($paid);
        $this->assertKeptPaid($invoice);
    }

    public function test_the_state_is_read_under_a_lock(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        DB::enableQueryLog();

        $this->send($invoice, Invoice::STATUS_PENDING);

        $queries = collect(DB::getQueryLog())->pluck('query');
        $lock = $queries->search(fn ($sql) => str_contains($sql, 'from `invoices`') && str_contains($sql, 'for update'));
        $write = $queries->search(fn ($sql) => str_starts_with($sql, 'update `invoices`'));
        $this->assertNotFalse($lock);
        $this->assertNotFalse($write);
        $this->assertLessThan($write, $lock);
    }

    /** The other changes of the team keep working. */
    #[TestWith([Invoice::STATUS_PAID, Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_PENDING, Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])]
    #[TestWith([Invoice::STATUS_FAILED, Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_CANCELLED, Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_DRAFT, Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_PENDING, Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_PAID, Invoice::STATUS_REFUNDED])]
    public function test_the_other_changes_are_saved(string $from, string $to): void
    {
        $invoice = $this->invoice($from);

        $this->send($invoice, $to)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([$to, 'After'], array_values($invoice->fresh()->only('status', 'notes')));
    }

    /** Staff read the page, the invoice changes, then they send the form of that page. */
    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    #[TestWith([Invoice::STATUS_PENDING])]
    public function test_a_form_opened_before_the_payment_leaves_the_paid_invoice_as_it_is(string $sent): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $form = $this->openForm($invoice);
        $invoice->complete();

        $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), ['status' => $sent, 'notes' => 'After'] + $form)
            ->assertRedirect()->assertSessionHas('error', __('admin.invoices.changed_meanwhile'))->assertSessionMissing('success');

        $this->assertKeptPaid($invoice);
        $this->assertNull($invoice->items()->sole()->cancelled_at, 'the line is still delivered');
    }

    public function test_a_paid_invoice_is_cancelled_by_the_form_that_shows_it_paid(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);

        $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), ['status' => Invoice::STATUS_CANCELLED] + $this->openForm($invoice))->assertRedirect()->assertSessionMissing('error');

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
    }

    /** A form sent back for a mistake keeps the state it was opened with. */
    public function test_a_form_sent_back_for_a_mistake_still_tells_what_it_showed(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $form = $this->openForm($invoice);
        $invoice->complete();

        $this->assertSame(Invoice::STATUS_PENDING, $this->withSession(['_old_input' => $form])->openForm($invoice)['shown_status']);
    }

    /** The payment is confirmed once the request has read the invoice. */
    public function test_the_api_answers_the_state_of_an_invoice_paid_meanwhile(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $paid = false;
        Invoice::retrieved(function (Invoice $read) use ($invoice, &$paid) {
            if (! $paid && $read->is($invoice)) {
                $paid = true;
                Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => '2026-12-01 10:00:00']);
            }
        });

        $response = $this->send($invoice, Invoice::STATUS_PAID, true)->assertOk();

        $this->assertTrue($paid);
        $this->assertSame([Invoice::STATUS_PAID, $invoice->fresh()->paid_at->toJSON()], [$response->json('status'), $response->json('paid_at')]);
        $this->assertSame('2026-12-01', $invoice->fresh()->paid_at?->toDateString(), 'the date of the payment is kept');
    }

    /** An extension may close the invoice as soon as it is paid: the form does not write its own state over it. */
    public function test_the_state_left_by_the_invoice_is_kept(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        Event::listen(InvoiceCompleted::class, fn (InvoiceCompleted $event) => $event->invoice->refund());

        $this->send($invoice, Invoice::STATUS_PAID);

        $this->assertSame([Invoice::STATUS_REFUNDED, 'After'], array_values($invoice->fresh()->only('status', 'notes')));
    }
}
