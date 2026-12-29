<?php

namespace Tests\Feature\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Core\Gateway\MollieType;
use App\Core\Gateway\StripeType;
use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Services\Core\PaymentTypeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\ScriptedGatewayType;
use Tests\Fixtures\ReadsInvoiceForm;
use Tests\Fixtures\ReopensInvoice;
use Tests\TestCase;

class ReopenedInvoicePaymentTest extends TestCase
{
    use GatewayTestHelpers;
    use ReadsInvoiceForm;
    use RefreshDatabase;
    use ReopensInvoice;

    /** Mollie names the payment on the invoice before the customer pays it, the others once it is paid. */
    #[TestWith(['stripe', false])]
    #[TestWith(['stripe', true])]
    #[TestWith(['mollie', false])]
    #[TestWith(['mollie', true])]
    #[TestWith(['paypal_method', false])]
    #[TestWith(['paypal_method', true])]
    public function test_a_payment_settles_an_invoice_once_and_a_new_one_settles_it_again(string $gateway, bool $asked): void
    {
        Event::fake([InvoiceCompleted::class]);
        $invoice = $this->invoiceOf($gateway);
        $this->announce($gateway, $invoice, 'tr_1');
        $this->assertSame([Invoice::STATUS_PAID, 'tr_1'], $this->settlement($invoice));
        $this->reopen($invoice);
        if ($asked) {
            $this->travel(1)->minutes();
            InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => $gateway]);
            $invoice->fresh()->update($gateway === 'mollie' ? ['external_id' => 'tr_2'] : []);
        }
        $reopened = $this->settlement($invoice);

        $this->announce($gateway, $invoice, 'tr_1');
        $this->assertSame([Invoice::STATUS_PENDING, $reopened[1]], $this->settlement($invoice));

        $this->announce($gateway, $invoice, 'tr_2');
        $this->announce($gateway, $invoice, 'tr_1');
        $this->announce($gateway, $invoice, 'tr_2');

        $this->assertSame([Invoice::STATUS_PAID, 'tr_2'], $this->settlement($invoice));
        $this->assertSame([], $this->toCheck($invoice));
        Event::assertDispatchedTimes(InvoiceCompleted::class, 2);
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_FAILED])]
    public function test_only_a_new_payment_settles_the_invoice_that_the_form_opened_again(string $status): void
    {
        $invoice = $this->invoiceOf('stripe', ['notes' => 'Note']);
        $this->announce('stripe', $invoice, 'tr_1');
        $send = fn (string $status, array $changes = []) => $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), $changes + ['status' => $status] + $this->openForm($invoice->fresh()));

        $send($status)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $send(Invoice::STATUS_CANCELLED, ['paid_at' => ''])->assertRedirect()->assertSessionHas('success');
        $send($status)->assertRedirect()->assertSessionHas('success');

        $this->announce('stripe', $invoice, 'tr_1');
        $this->assertSame([$status, 'tr_1'], $this->settlement($invoice));
        $this->announce('stripe', $invoice, 'tr_2');
        $this->assertSame([[Invoice::STATUS_PAID, 'tr_2'], []], [$this->settlement($invoice), $this->toCheck($invoice)]);
    }

    #[TestWith(['stripe', 'tr_1'])]
    #[TestWith(['mollie', 'tr_2'])]
    public function test_a_payment_that_settled_an_invoice_before_its_history_named_it_counts_once(string $gateway, string $asked): void
    {
        $invoice = $this->invoiceOf($gateway, ['external_id' => 'tr_1', 'status' => Invoice::STATUS_PAID, 'paid_at' => '2026-01-02 03:04:05']);
        $this->announce($gateway, $invoice, 'tr_1');
        $this->reopen($invoice);
        $invoice->fresh()->update(['external_id' => $asked]);

        $this->announce($gateway, $invoice, 'tr_1');
        $this->assertSame([[Invoice::STATUS_PENDING, $asked], []], [$this->settlement($invoice), $this->toCheck($invoice)]);

        $this->announce($gateway, $invoice, 'tr_2');
        $this->assertSame([Invoice::STATUS_PAID, 'tr_2'], $this->settlement($invoice));
        $this->assertEquals(['gateway' => $gateway, 'external_id' => 'tr_1', 'paid_at' => '02/01/2026 03:04'], $invoice->logs()->where('status', InvoiceLog::PAID_INVOICE)->oldest('id')->first()->context);
    }

    public function test_an_old_invoice_that_staff_reopen_leaves_the_recent_payments_to_check(): void
    {
        $recent = $this->invoiceOf('stripe', ['status' => Invoice::STATUS_CANCELLED]);
        $recent->recordUnappliedPayment('tr_9', 100, 'EUR', 'stripe');
        $old = $this->createInvoice(['paymethod' => 'stripe', 'external_id' => 'tr_1', 'status' => Invoice::STATUS_PAID, 'paid_at' => now()->subYear()]);

        $this->reopen($old);
        InvoiceLog::forgetPaymentsToCheck();

        $this->assertSame(['count' => 1, 'invoice' => $recent->id], InvoiceLog::paymentsToCheck());
    }

    /** Its reference can already be the one of the new payment. */
    public function test_an_invoice_reopened_before_its_history_named_the_payment_accepts_a_new_one(): void
    {
        $invoice = $this->invoiceOf('mollie', ['external_id' => 'tr_2', 'paid_at' => now()->subDay()]);

        $this->announce('mollie', $invoice, 'tr_2');

        $this->assertSame([Invoice::STATUS_PAID, 'tr_2'], $this->settlement($invoice));
    }

    /** Staff can mark as paid an invoice whose Mollie payment is still open. */
    public function test_a_payment_received_after_staff_marked_the_invoice_as_paid_is_to_check(): void
    {
        $invoice = $this->invoiceOf('mollie', ['external_id' => 'tr_1']);
        $invoice->complete(false, allowClosed: true);

        $this->announce('mollie', $invoice, 'tr_1');

        $this->assertSame(['tr_1'], $this->toCheck($invoice));
    }

    /** The invoice keeps the reference that Mollie gave when the customer chose the balance instead. */
    public function test_a_payment_received_after_the_balance_paid_the_invoice_is_to_check(): void
    {
        $invoice = $this->invoiceOf('mollie', ['external_id' => 'tr_1']);
        $invoice->customer->update(['balance' => 100]);
        $this->assertTrue($invoice->addBalance(100));

        $this->announce('mollie', $invoice, 'tr_1');

        $this->assertSame(['tr_1'], $this->toCheck($invoice));
    }

    public function test_a_payment_settles_an_invoice_that_staff_marked_as_paid_then_reopened(): void
    {
        $invoice = $this->invoiceOf('mollie', ['external_id' => 'tr_1']);
        $invoice->complete(false, allowClosed: true);
        $this->reopen($invoice);

        $this->announce('mollie', $invoice, 'tr_1');

        $this->assertSame([[Invoice::STATUS_PAID, 'tr_1'], []], [$this->settlement($invoice), $this->toCheck($invoice)]);
    }

    public function test_a_reopened_invoice_that_names_no_payment_can_be_settled(): void
    {
        $invoice = $this->invoiceOf('stripe', ['status' => Invoice::STATUS_PAID, 'paid_at' => now()->subDay()]);
        $this->reopen($invoice);

        $invoice->complete();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_an_invoice_that_failed_before_any_payment_accepts_the_one_it_waited_for(): void
    {
        $invoice = $this->invoiceOf('mollie', ['external_id' => 'tr_1']);
        $invoice->update(['status' => Invoice::STATUS_FAILED]);

        $this->announce('mollie', $invoice, 'tr_1');

        $this->assertSame([Invoice::STATUS_PAID, 'tr_1'], $this->settlement($invoice));
    }

    public function test_staff_can_mark_a_reopened_invoice_as_paid_again(): void
    {
        $invoice = $this->invoiceOf('stripe');
        $this->announce('stripe', $invoice, 'tr_1');
        $this->reopen($invoice);

        $invoice->fresh()->complete(false, allowClosed: true);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    /** A page opened again pays nothing until the customer asks to pay the reopened invoice. */
    public function test_the_page_of_a_payment_by_the_balance_debits_it_once_for_each_time_the_customer_asks(): void
    {
        $this->createGateway('balance');
        $invoice = $this->createInvoice(['paymethod' => 'balance']);
        $invoice->customer->update(['balance' => 500]);
        $page = route('gateways.return', [$invoice, 'balance']);
        $this->actingAs($invoice->customer);
        $balance = fn () => (float) $invoice->customer->fresh()->balance;

        $invoice->pay(Gateway::where('uuid', 'balance')->sole(), request());
        $this->get($page);
        $this->assertSame([Invoice::STATUS_PAID, 400.0], [$invoice->fresh()->status, $balance()]);
        $this->reopen($invoice);
        $this->get($page);
        $this->assertSame([Invoice::STATUS_PENDING, 400.0], [$invoice->fresh()->status, $balance()]);

        $invoice->fresh()->pay(Gateway::where('uuid', 'balance')->sole(), request());
        $this->get($page);
        $this->assertSame([Invoice::STATUS_PAID, 300.0], [$invoice->fresh()->status, $balance()]);
    }

    /** An extension can name the payment on the invoice when the customer comes back only. */
    public function test_a_payment_named_at_the_return_of_the_customer_settles_a_reopened_invoice(): void
    {
        app(PaymentTypeService::class)->add(ScriptedGatewayType::UUID, ScriptedGatewayType::class);
        $invoice = $this->invoiceOf(ScriptedGatewayType::UUID);
        $comeBack = function (string $payment) use ($invoice) {
            ScriptedGatewayType::$onReturn = fn (Invoice $invoice) => $invoice->fill(['external_id' => $payment])->complete();
            $this->actingAs($invoice->customer)->get(route('gateways.return', [$invoice, ScriptedGatewayType::UUID]))->assertRedirect(route('front.invoices.show', $invoice));

            return $this->settlement($invoice);
        };
        $this->assertSame([Invoice::STATUS_PAID, 'tr_1'], $comeBack('tr_1'));
        $this->reopen($invoice);

        $this->assertSame([Invoice::STATUS_PENDING, 'tr_1'], $comeBack('tr_1'));
        $this->assertSame([Invoice::STATUS_PAID, 'tr_2'], $comeBack('tr_2'));

        $this->assertSame([], $this->toCheck($invoice));
    }

    /** Its page can still be open when staff delete the invoice. */
    #[TestWith(['stripe'])]
    #[TestWith(['mollie'])]
    #[TestWith(['paypal_method'])]
    public function test_a_payment_received_for_a_deleted_invoice_is_written_in_its_history(string $gateway): void
    {
        Event::fake([InvoiceCompleted::class]);
        $invoice = $this->invoiceOf($gateway);
        $invoice->delete();

        $this->announce($gateway, $invoice, 'tr_1');
        $this->announce($gateway, $invoice, 'tr_1');

        $this->assertSame(['tr_1'], $this->toCheck($invoice));
        $stored = Invoice::withTrashed()->find($invoice->id);
        $this->assertSame([true, Invoice::STATUS_PENDING, null], [$stored->trashed(), $stored->status, $stored->paid_at]);
        Event::assertNotDispatched(InvoiceCompleted::class);
    }

    /** Staff refunded it or used it another way. */
    #[TestWith(['stripe'])]
    #[TestWith(['mollie'])]
    #[TestWith(['paypal_method'])]
    public function test_a_payment_that_staff_checked_leaves_a_reopened_invoice_to_pay(string $gateway): void
    {
        $invoice = $this->invoiceOf($gateway);
        $invoice->cancel();
        $this->announce($gateway, $invoice, 'tr_1');
        $invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->sole()->markAsChecked($this->createAdminModel());
        $this->reopen($invoice);

        $this->announce($gateway, $invoice, 'tr_1');
        $this->assertSame([Invoice::STATUS_PENDING, ['tr_1']], [$invoice->fresh()->status, $this->toCheck($invoice)]);

        $this->announce($gateway, $invoice, 'tr_2');
        $this->assertSame([Invoice::STATUS_PAID, 'tr_2'], $this->settlement($invoice));
    }

    /** Staff did not deal with it yet. */
    public function test_a_payment_to_check_settles_the_invoice_that_staff_reopen(): void
    {
        $invoice = $this->invoiceOf('mollie');
        $invoice->cancel();
        $this->announce('mollie', $invoice, 'tr_1');
        $this->reopen($invoice);

        $this->announce('mollie', $invoice, 'tr_1');

        $this->assertSame([Invoice::STATUS_PAID, 'tr_1'], $this->settlement($invoice));
    }

    /** An extension can name no payment at all. */
    public function test_a_checked_payment_without_a_reference_does_not_hold_back_the_next_one(): void
    {
        $invoice = $this->invoiceOf('stripe');
        $invoice->cancel();
        $invoice->fresh()->complete();
        $invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->sole()->markAsChecked($this->createAdminModel());
        $this->reopen($invoice);

        $invoice->fresh()->fill(['external_id' => ''])->complete();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_new_payment_received_after_a_reopened_invoice_was_cancelled_is_to_check(): void
    {
        $invoice = $this->invoiceOf('mollie');
        $this->announce('mollie', $invoice, 'tr_1');
        $this->reopen($invoice, ['external_id' => 'tr_2']);
        $invoice->fresh()->cancel();

        $this->announce('mollie', $invoice, 'tr_2');

        $this->assertSame(['tr_2'], $this->toCheck($invoice));
    }

    /** An extension can name the payment on the invoice once it settled it. */
    #[TestWith([ScriptedGatewayType::UUID, 'tr_1', []])]
    #[TestWith([ScriptedGatewayType::UUID, 'tr_2', ['tr_2']])]
    #[TestWith(['stripe', 'tr_1', ['tr_1']])]
    public function test_a_payment_named_after_it_settled_the_invoice_is_to_check_only_when_it_is_another_one(string $gateway, string $payment, array $toCheck): void
    {
        $invoice = $this->invoiceOf(ScriptedGatewayType::UUID);
        $invoice->complete();
        $invoice->update(['external_id' => 'tr_1']);

        foreach (range(1, 2) as $ignored) {
            $invoice->fresh()->fill(['paymethod' => $gateway, 'external_id' => $payment])->complete();
        }

        $this->assertSame($toCheck, $this->toCheck($invoice));
        $this->assertSame([Invoice::STATUS_PAID, 'tr_1'], $this->settlement($invoice));
    }

    /** An extension can name the payment on the invoice before it settles it. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_second_payment_is_to_check_when_the_first_one_named_nothing(bool $saved): void
    {
        $invoice = $this->invoiceOf(ScriptedGatewayType::UUID);
        $invoice->complete();

        foreach (range(1, 2) as $ignored) {
            $second = $invoice->fresh()->fill(['external_id' => 'tr_2']);
            $saved && $second->save();
            $second->complete();
        }

        $this->assertSame(['tr_2'], $this->toCheck($invoice));
    }

    public function test_a_payment_named_after_it_settled_the_invoice_counts_once(): void
    {
        $invoice = $this->invoiceOf(ScriptedGatewayType::UUID);
        $invoice->complete();
        foreach (['tr_1', 'tr_9'] as $reference) {
            $invoice->update(['external_id' => $reference]);
        }
        $this->assertSame(['tr_1'], $invoice->logs()->where('status', InvoiceLog::PAID_INVOICE)->get()->pluck('context.external_id')->all());
        $this->reopen($invoice, ['external_id' => 'tr_1']);

        $invoice->fresh()->complete();
        $this->assertSame([Invoice::STATUS_PENDING, []], [$invoice->fresh()->status, $this->toCheck($invoice)]);

        $invoice->fresh()->fill(['external_id' => 'tr_2'])->complete();
        $this->assertSame([Invoice::STATUS_PAID, 'tr_2'], $this->settlement($invoice));
    }

    /** Staff who mark an invoice as paid name no payment. */
    public function test_a_payment_named_after_staff_marked_the_invoice_as_paid_is_to_check(): void
    {
        $invoice = $this->invoiceOf(ScriptedGatewayType::UUID);
        $invoice->complete(false, allowClosed: true);
        $invoice->update(['external_id' => 'tr_1']);

        $invoice->fresh()->complete();

        $this->assertSame([['tr_1'], []], [$this->toCheck($invoice), $invoice->logs()->where('status', InvoiceLog::PAID_INVOICE)->sole()->context]);
    }

    /** The invoice names another gateway until its card is charged. */
    #[TestWith(['stripe', StripeType::class])]
    #[TestWith(['mollie', MollieType::class])]
    public function test_the_history_names_the_gateway_of_the_card_that_was_charged(string $gateway, string $type): void
    {
        $invoice = $this->invoiceOf($gateway, ['paymethod' => 'balance']);
        $invoice->customer->attachMetadata('mollie_customer_id', 'cst_1');
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_proof');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_proof');
        $gateway === 'mollie' ? $this->fakeMolliePayment($invoice, '100.00', id: 'tr_1') : $this->fakeStripePaymentIntent(10000, 'tr_1');

        $result = (new $type)->payInvoice($invoice->fresh(), new PaymentMethodSourceDTO('card_1', 'visa', '4242', '12', '30', $invoice->customer_id, $gateway));
        $this->announce($gateway, $invoice, 'tr_1');

        $this->assertTrue($result->success, (string) $result->message);
        $this->assertSame([Invoice::STATUS_PAID, 'tr_1'], $this->settlement($invoice));
        $this->assertEquals([['gateway' => $gateway, 'external_id' => 'tr_1']], $invoice->logs()->where('status', InvoiceLog::PAID_INVOICE)->get()->pluck('context')->all());
        $this->assertSame([], $this->toCheck($invoice));
    }

    private function invoiceOf(string $gateway, array $attributes = []): Invoice
    {
        $this->createGateway($gateway);

        return $this->createInvoice($attributes + ['paymethod' => $gateway]);
    }

    private function announce(string $gateway, Invoice $invoice, string $payment): void
    {
        if ($gateway === 'stripe') {
            $this->fakeStripePaymentIntent(10000, $payment);
            $this->postStripeEvent(['amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_status' => 'paid', 'payment_intent' => $payment, 'metadata' => ['invoice_id' => (string) $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')]])->assertOk();
        } elseif ($gateway === 'mollie') {
            $this->fakeMolliePayment($invoice, '100.00', id: $payment);
            $this->post('/gateways/mollie/notification', ['id' => $payment])->assertOk();
        } else {
            $this->setEnvValue('PAYPAL_EMAIL', 'merchant@example.test');
            Http::fake(['*' => Http::response('VERIFIED')]);
            $this->post('/gateways/paypal_method/notification', ['txn_id' => $payment, 'payment_status' => 'Completed', 'mc_gross' => '100.00', 'mc_currency' => 'EUR', 'receiver_email' => 'merchant@example.test', 'custom' => (string) $invoice->id])->assertOk();
        }
    }

    /** @return array{0: string, 1: string|null} */
    private function settlement(Invoice $invoice): array
    {
        return [$invoice->fresh()->status, $invoice->fresh()->external_id];
    }

    private function toCheck(Invoice $invoice): array
    {
        return $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->get()->map(fn (InvoiceLog $log) => $log->context['external_id'])->all();
    }
}
