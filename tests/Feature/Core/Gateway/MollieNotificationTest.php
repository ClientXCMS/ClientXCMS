<?php

namespace Tests\Feature\Core\Gateway;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class MollieNotificationTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private function notify(string $value, ?string $currency = null, array $attributes = []): Invoice
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(array_merge(['total' => 12, 'subtotal' => 12], $attributes));
        $this->fakeMolliePayment($invoice, $value, true, $currency);

        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();

        return $invoice->fresh();
    }

    public function test_lower_amount_keeps_invoice_pending(): void
    {
        $this->assertSame(Invoice::STATUS_PENDING, $this->notify('1.20')->status);
    }

    public function test_higher_amount_keeps_invoice_pending(): void
    {
        $this->assertSame(Invoice::STATUS_PENDING, $this->notify('12.01')->status);
    }

    public function test_other_currency_keeps_invoice_pending(): void
    {
        $this->assertSame(Invoice::STATUS_PENDING, $this->notify('12.00', 'USD')->status);
    }

    public function test_malformed_amount_keeps_invoice_pending(): void
    {
        $this->assertSame(Invoice::STATUS_PENDING, $this->notify('12')->status);
    }

    public function test_matching_payment_pays_invoice(): void
    {
        $invoice = $this->notify('12.00', 'eur');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertSame('tr_proof', $invoice->external_id);
    }

    public function test_decimal_total_matches_exact_value(): void
    {
        $this->assertSame(Invoice::STATUS_PAID, $this->notify('19.99', null, ['total' => 19.99, 'subtotal' => 19.99])->status);
    }

    public function test_open_payment_keeps_invoice_pending(): void
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(['total' => 12, 'subtotal' => 12]);
        $this->fakeMolliePayment($invoice, '12.00', false);

        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_replay_on_paid_invoice_does_not_complete_twice(): void
    {
        Event::fake([InvoiceCompleted::class]);

        $invoice = $this->notify('12.00', null, ['status' => Invoice::STATUS_PAID]);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        Event::assertNotDispatched(InvoiceCompleted::class);
    }

    /** The reference is already the one of Mollie when the balance paid an invoice sent to Mollie first. */
    #[TestWith(['1.20', 'EUR', 'pending', 'balance', null, InvoiceLog::PAYMENT_MISMATCH])]
    #[TestWith(['12.00', 'USD', 'pending', 'mollie', 'tr_proof', InvoiceLog::PAYMENT_MISMATCH])]
    #[TestWith(['12.00', 'EUR', 'paid', 'stripe', 'pi_1', InvoiceLog::PAYMENT_NOT_APPLIED])]
    #[TestWith(['12.00', 'EUR', 'paid', 'balance', 'tr_proof', InvoiceLog::PAYMENT_NOT_APPLIED])]
    #[TestWith(['12.00', 'EUR', 'cancelled', 'mollie', 'tr_proof', InvoiceLog::PAYMENT_NOT_APPLIED])]
    #[TestWith(['12.00', 'EUR', 'refunded', 'stripe', 'pi_1', InvoiceLog::PAYMENT_NOT_APPLIED])]
    public function test_a_payment_that_cannot_be_applied_is_written_once_in_the_history(string $value, string $currency, string $status, string $paymethod, ?string $reference, string $expected): void
    {
        $invoice = $this->notify($value, $currency, ['status' => $status, 'paymethod' => $paymethod, 'external_id' => $reference]);
        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();

        $this->assertEquals([[$expected, ['gateway' => 'mollie', 'external_id' => 'tr_proof', 'amount' => $value, 'currency' => $currency]]], $this->trace($invoice));
        $this->assertSame([$status, $paymethod, $reference], [$invoice->fresh()->status, $invoice->fresh()->paymethod, $invoice->fresh()->external_id]);
    }

    public function test_the_payment_that_settled_the_invoice_adds_nothing_to_check(): void
    {
        $invoice = $this->notify('12.00', 'EUR', ['paymethod' => 'mollie']);
        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();

        $this->assertSame([Invoice::STATUS_PAID, []], [$invoice->status, $this->trace($invoice)]);
    }

    /** Mollie announces a payment again when the shop gives it back. */
    #[TestWith(['12.00', []])]
    #[TestWith(['5.00', ['7.00']])]
    public function test_a_payment_given_back_does_not_settle_the_invoice(string $refunded, array $toCheck): void
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(['total' => 12, 'subtotal' => 12]);
        $this->fakeMolliePayment($invoice, '12.00', true, payment: ['amountRefunded' => ['currency' => 'EUR', 'value' => $refunded]]);

        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();

        $this->assertSame([Invoice::STATUS_PENDING, $toCheck], [$invoice->fresh()->status, $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->get()->pluck('context.amount')->all()]);
    }

    public function test_an_open_payment_leaves_the_reference_of_a_paid_invoice(): void
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(['total' => 12, 'subtotal' => 12, 'status' => Invoice::STATUS_PAID, 'paymethod' => 'stripe', 'external_id' => 'pi_1']);
        $this->fakeMolliePayment($invoice, '12.00', false);

        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();

        $this->assertSame(['pi_1', []], [$invoice->fresh()->external_id, $this->trace($invoice)]);
    }

    private function trace(Invoice $invoice): array
    {
        return $invoice->logs()->whereIn('status', [InvoiceLog::PAYMENT_MISMATCH, InvoiceLog::PAYMENT_NOT_APPLIED])->get()->map(fn (InvoiceLog $log) => [$log->status, $log->context])->all();
    }
}
