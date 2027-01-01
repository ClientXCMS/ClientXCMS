<?php

namespace Tests\Feature\Billing;

use App\Contracts\Billing\PaymentLedgerRecorderInterface;
use App\Events\Core\Invoice\InvoiceFailed;
use App\Models\Account\Customer;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** What a customer paid once is not asked again, whichever way the team or a gateway changes the state. */
class PaidInvoiceStaysPaidTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Customer::factory()->create();
    }

    private function invoice(string $status, bool $paid = false): Invoice
    {
        $invoice = Invoice::factory()->create(['status' => $status, 'currency' => 'EUR', 'subtotal' => 20, 'tax' => 0, 'total' => 20, 'balance' => 0, 'created_at' => now()->subDay(), 'paid_at' => $paid ? now() : null]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => 1, 'unit_price_ht' => 20, 'unit_price_ttc' => 20, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 0]);

        return $invoice->fresh();
    }

    /** The import of the v1 gives every invoice, paid or not, a date of payment equal to the one of its creation. */
    private function imported(string $status): Invoice
    {
        $invoice = $this->invoice($status);
        Invoice::whereKey($invoice->id)->update(['created_at' => '2023-01-05 10:00:00', 'paid_at' => '2023-01-05 10:00:00']);

        return $invoice->fresh();
    }

    private function failAll(Invoice ...$invoices): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['action' => 'fail', 'ids' => implode(',', array_column($invoices, 'id'))]);
    }

    private function sendForm(Invoice $invoice, string $status, array $fields = []): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), $fields + ['status' => $status, 'notes' => 'After', 'paymethod' => 'balance', 'fees' => '0.00', 'tax' => '0.00', 'currency' => 'EUR', 'due_date' => now()->addWeek()->toDateString(), 'paid_at' => $invoice->paid_at?->toDateTimeString()]);
    }

    public function test_the_mass_action_leaves_a_paid_invoice_and_says_why(): void
    {
        Event::fake([InvoiceFailed::class]);
        [$paid, $open] = [$this->invoice(Invoice::STATUS_PAID, true), $this->invoice(Invoice::STATUS_PENDING)];

        $this->failAll($paid, $open)->assertRedirect()->assertSessionHas('error', __('admin.invoices.paid_stays_paid', ['state' => __('global.states.failed')]));

        $this->assertSame([Invoice::STATUS_PAID, Invoice::STATUS_FAILED], [$paid->fresh()->status, $open->fresh()->status]);
        $this->assertNull($paid->items()->sole()->cancelled_at, 'the line is still delivered');
        Event::assertDispatchedTimes(InvoiceFailed::class, 1);
    }

    /** A refusal of a gateway that comes once another payment settled the invoice. */
    public function test_an_invoice_paid_since_it_was_read_does_not_fail(): void
    {
        Event::fake([InvoiceFailed::class]);
        $read = $this->invoice(Invoice::STATUS_PENDING);
        Invoice::whereKey($read->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
        $steps = [];
        DB::listen(function ($query) use (&$steps) {
            if (str_contains($query->sql, '`invoices`')) {
                $steps[] = str_contains($query->sql, 'for update') ? 'lock' : 'other';
            }
        });

        $read->fail();

        $this->assertSame([Invoice::STATUS_PAID, Invoice::STATUS_PAID], [$read->status, $read->fresh()->status], 'the caller sees the state that was kept');
        $this->assertSame('lock', $steps[0]);
        Event::assertNotDispatched(InvoiceFailed::class);
    }

    #[TestWith([Invoice::STATUS_CANCELLED, Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_CANCELLED, Invoice::STATUS_FAILED])]
    #[TestWith([Invoice::STATUS_CANCELLED, Invoice::STATUS_DRAFT])]
    #[TestWith([Invoice::STATUS_REFUNDED, Invoice::STATUS_PENDING])]
    public function test_an_invoice_closed_after_its_payment_is_not_opened_again(string $from, string $to): void
    {
        $invoice = $this->invoice($from, true);

        $this->sendForm($invoice, $to)->assertUnprocessable()->assertJsonValidationErrors(['status' => __('admin.invoices.closed_after_payment', ['state' => __('global.states.'.$to)])]);

        $this->assertSame($from, $invoice->fresh()->status);
    }

    /** The form of an open invoice shows no date of payment. */
    public function test_the_form_that_marks_an_invoice_as_paid_keeps_the_date(): void
    {
        $this->freezeSecond();
        [$today, $chosen] = [$this->invoice(Invoice::STATUS_PENDING), $this->invoice(Invoice::STATUS_PENDING)];

        $this->sendForm($today, Invoice::STATUS_PAID, ['paid_at' => '']);
        $this->sendForm($chosen, Invoice::STATUS_PAID, ['paid_at' => '2026-12-01 10:00:00']);

        $this->assertSame([now()->toDateTimeString(), '2026-12-01 10:00:00'], [$today->fresh()->paid_at?->toDateTimeString(), $chosen->fresh()->paid_at->toDateTimeString()]);
    }

    /** An invoice marked as paid by mistake: the team does what the message says. */
    public function test_an_invoice_closed_without_a_payment_can_be_opened_again(): void
    {
        $open = $this->invoice(Invoice::STATUS_PENDING);
        $this->sendForm($open, Invoice::STATUS_PAID);
        $this->assertStringContainsString('marquée payée par erreur, annulez-la en vidant sa date de paiement', $this->refusal($open->fresh()));

        $this->sendForm($open->fresh(), Invoice::STATUS_CANCELLED, ['paid_at' => ''])->assertRedirect();
        $this->sendForm($open->fresh(), Invoice::STATUS_PENDING)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($open->fresh()->canPay());
    }

    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    public function test_the_message_of_a_closed_invoice_does_not_offer_to_give_the_money_back(string $status): void
    {
        $closed = $this->invoice($status, true);
        $message = $this->refusal($closed);
        $this->assertStringNotContainsString('avoir.', $message);
        $this->assertStringContainsString('marquée payée par erreur, videz sa date de paiement', $message);

        $this->sendForm($closed->fresh(), $status, ['paid_at' => ''])->assertRedirect();
        $this->sendForm($closed->fresh(), Invoice::STATUS_PENDING)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($closed->fresh()->canPay());
    }

    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    public function test_an_invoice_opened_again_then_paid_delivers_what_is_left_once(string $status): void
    {
        $customer = Customer::first();
        $customer->update(['balance' => 0]);
        $invoice = $this->invoice(Invoice::STATUS_PAID, true);
        $left = $invoice->items()->sole();
        $left->update(['type' => 'add_fund']);
        $delivered = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'add_fund', 'unit_price_ht' => 7, 'unit_price_ttc' => 7, 'delivered_at' => now()->subHour()]);

        $this->sendForm($invoice->fresh(), $status)->assertRedirect();
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->assertSame(0.0, (float) $customer->fresh()->balance, 'nothing leaves while the invoice is closed');
        $this->sendForm($invoice->fresh(), $status, ['paid_at' => ''])->assertRedirect();
        $this->sendForm($invoice->fresh(), Invoice::STATUS_PENDING)->assertRedirect()->assertSessionHasNoErrors();
        $invoice->fresh()->fill(['external_id' => 'second-payment'])->complete();
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertNotNull($left->fresh()->delivered_at, 'the line paid for is delivered');
        $this->assertSame(20.0, (float) $customer->fresh()->balance, 'the line delivered before the invoice was closed is not delivered again');
        $this->assertEquals($delivered->delivered_at, $delivered->fresh()->delivered_at);
    }

    private function refusal(Invoice $invoice): string
    {
        app()->setLocale('fr');

        return $this->sendForm($invoice, Invoice::STATUS_PENDING)->assertUnprocessable()->json('errors.status.0');
    }

    #[TestWith([Invoice::STATUS_PENDING, true])]
    #[TestWith([Invoice::STATUS_CANCELLED, false])]
    #[TestWith([Invoice::STATUS_REFUNDED, false])]
    public function test_an_invoice_that_was_not_paid_can_fail(string $from, bool $date): void
    {
        $invoice = $this->invoice($from, $date);

        $this->failAll($invoice)->assertSessionHas('error', '');

        $this->assertSame(Invoice::STATUS_FAILED, $invoice->fresh()->status);
        $this->assertNotNull($invoice->items()->sole()->cancelled_at);
    }

    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    public function test_an_imported_invoice_that_was_never_paid_can_be_opened_again(string $status): void
    {
        $closed = $this->imported($status);
        $closedHere = $this->imported(Invoice::STATUS_PENDING);
        $closedHere->cancel();
        // The lines of another invoice say nothing about these.
        $this->imported(Invoice::STATUS_PENDING)->refund();

        foreach ([$closed, $closedHere] as $invoice) {
            $this->sendForm($invoice, Invoice::STATUS_PENDING)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        }
    }

    /** A refund says that money came in: the team tells otherwise by emptying the date, as the message says. */
    public function test_an_imported_invoice_refunded_by_mistake_opens_again_without_its_date(): void
    {
        $invoice = $this->imported(Invoice::STATUS_PENDING);
        $invoice->refund();

        $this->assertStringContainsString('marquée payée par erreur, videz sa date de paiement', $this->refusal($invoice->fresh()));
        $this->sendForm($invoice->fresh(), Invoice::STATUS_REFUNDED, ['paid_at' => ''])->assertRedirect();
        $this->sendForm($invoice->fresh(), Invoice::STATUS_PENDING)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($invoice->fresh()->canPay());
    }

    #[DataProvider('proofs_of_payment')]
    public function test_an_imported_invoice_that_was_paid_is_not_opened_again(string $imported, \Closure $proof): void
    {
        $invoice = $this->imported($imported);
        $proof($invoice);
        $closed = $invoice->fresh();

        $this->sendForm($closed, Invoice::STATUS_PENDING)->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertSame($closed->status, $invoice->fresh()->status);
    }

    public static function proofs_of_payment(): array
    {
        return [
            'its line was delivered' => [Invoice::STATUS_CANCELLED, fn (Invoice $invoice) => $invoice->items()->update(['delivered_at' => now()])],
            'its line was refunded' => [Invoice::STATUS_REFUNDED, fn (Invoice $invoice) => $invoice->items()->update(['refunded_at' => '2023-02-01 10:00:00'])],
            'a payment is in the ledger' => [Invoice::STATUS_CANCELLED, fn (Invoice $invoice) => app(PaymentLedgerRecorderInterface::class)->record($invoice, 'payment', '20.00', now(), 'invoice-paid:'.$invoice->uuid)],
            'a credit note was made for it' => [Invoice::STATUS_CANCELLED, fn (Invoice $invoice) => CreditNote::create(['credit_note_number' => 'AV-1', 'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'amount' => 20, 'tax' => 0, 'currency' => 'EUR'])->delete()],
            'it was paid when it was cancelled' => [Invoice::STATUS_PAID, fn (Invoice $invoice) => $invoice->cancel()],
            'it was paid when it was refunded' => [Invoice::STATUS_PAID, fn (Invoice $invoice) => $invoice->refund()],
        ];
    }

    public function test_the_history_tells_that_an_invoice_was_paid_when_it_was_closed(): void
    {
        [$paid, $open] = [$this->invoice(Invoice::STATUS_PAID, true), $this->invoice(Invoice::STATUS_PENDING)];

        $paid->cancel();
        $open->cancel();

        $this->assertSame([['previous_status' => Invoice::STATUS_PAID], []], InvoiceLog::where('status', InvoiceLog::CANCEL_INVOICE)->orderBy('id')->get()->pluck('context')->all());
    }
}
