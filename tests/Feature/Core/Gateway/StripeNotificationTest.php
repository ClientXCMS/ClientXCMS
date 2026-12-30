<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class StripeNotificationTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private function checkoutSession(Invoice $invoice, array $overrides = []): array
    {
        return array_merge([
            'amount_subtotal' => 10000,
            'amount_total' => 10000,
            'currency' => 'eur',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_test_proof',
            'metadata' => ['invoice_id' => (string) $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')],
        ], $overrides);
    }

    private function pendingInvoice(array $attributes = []): Invoice
    {
        $this->createGateway('stripe');
        $this->fakeStripePaymentIntent(10000);

        return $this->createInvoice(array_merge(['total' => 100, 'subtotal' => 100], $attributes));
    }

    private function trace(Invoice $invoice): array
    {
        return $invoice->logs()->whereIn('status', [InvoiceLog::PAYMENT_MISMATCH, InvoiceLog::PAYMENT_NOT_APPLIED])->orderBy('id')->get()
            ->map(fn (InvoiceLog $log) => [$log->status, $log->context['gateway'], $log->context['external_id'], $log->context['amount'], $log->context['currency']])->all();
    }

    #[TestWith([['amount_subtotal' => 100, 'amount_total' => 100], '1.00', 'EUR'])]
    #[TestWith([['currency' => 'usd'], '100.00', 'USD'])]
    #[TestWith([['amount_total' => 9000], '90.00', 'EUR'])]
    public function test_a_payment_that_does_not_match_the_invoice_is_written_once_in_its_history(array $session, string $amount, string $currency): void
    {
        $invoice = $this->pendingInvoice(['paymethod' => 'balance']);

        foreach (range(1, 2) as $ignored) {
            $this->postStripeEvent($this->checkoutSession($invoice, $session))->assertOk()->assertExactJson(['success' => false, 'message' => 'Invoice left pending']);
        }

        $this->assertSame([[InvoiceLog::PAYMENT_MISMATCH, 'stripe', 'pi_test_proof', $amount, $currency]], $this->trace($invoice));
    }

    public function test_a_payment_of_an_invoice_paid_another_way_is_written_once_in_its_history(): void
    {
        $invoice = $this->pendingInvoice(['status' => Invoice::STATUS_PAID, 'paymethod' => 'balance', 'external_id' => 'ctx-1']);

        foreach (range(1, 2) as $ignored) {
            $this->postStripeEvent($this->checkoutSession($invoice))->assertOk()->assertExactJson(['success' => 'Invoice already paid']);
        }

        $this->assertSame([[InvoiceLog::PAYMENT_NOT_APPLIED, 'stripe', 'pi_test_proof', '100.00', 'EUR']], $this->trace($invoice));
        $this->assertSame(['balance', 'ctx-1'], [$invoice->fresh()->paymethod, $invoice->fresh()->external_id]);
    }

    #[DataProvider('closedStatuses')]
    public function test_a_payment_of_a_closed_invoice_is_written_in_its_history(string $status): void
    {
        $invoice = $this->pendingInvoice(['status' => $status, 'paymethod' => 'stripe', 'external_id' => 'pi_original']);

        $this->postStripeEvent($this->checkoutSession($invoice, ['amount_total' => 12000]))->assertOk();

        $this->assertSame([$status, 'pi_original'], [$invoice->fresh()->status, $invoice->fresh()->external_id]);
        $this->assertSame([[InvoiceLog::PAYMENT_NOT_APPLIED, 'stripe', 'pi_test_proof', '120.00', 'EUR']], $this->trace($invoice));
    }

    public function test_a_session_without_a_payment_adds_nothing_to_the_history(): void
    {
        $paid = $this->pendingInvoice(['status' => Invoice::STATUS_PAID, 'paymethod' => 'balance', 'external_id' => 'ctx-1']);
        $pending = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($paid, ['payment_status' => 'unpaid']))->assertOk();
        $this->postStripeEvent($this->checkoutSession($paid, ['payment_status' => 'unpaid']), 'checkout.session.async_payment_failed')->assertOk();
        $this->postStripeEvent($this->checkoutSession($pending, ['payment_status' => 'unpaid']))->assertOk();

        $this->assertSame([[], []], [$this->trace($paid), $this->trace($pending)]);
    }

    public function test_an_invoice_paid_after_the_payer_chose_another_way_names_the_gateway_that_was_paid(): void
    {
        $invoice = $this->pendingInvoice(['paymethod' => 'bank_transfert']);

        foreach (range(1, 2) as $ignored) {
            $this->postStripeEvent($this->checkoutSession($invoice))->assertOk();
        }

        $this->assertSame([Invoice::STATUS_PAID, 'stripe', []], [$invoice->fresh()->status, $invoice->fresh()->paymethod, $this->trace($invoice)]);
    }

    public function test_lower_amount_keeps_invoice_pending(): void
    {
        $invoice = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($invoice, ['amount_subtotal' => 100, 'amount_total' => 100]))->assertOk();

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_other_currency_keeps_invoice_pending(): void
    {
        $invoice = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($invoice, ['currency' => 'usd']))->assertOk();

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_unpaid_session_keeps_invoice_pending(): void
    {
        $invoice = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($invoice, ['payment_status' => 'unpaid']))->assertOk();

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_async_payment_failed_marks_invoice_as_failed(): void
    {
        $invoice = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($invoice, ['payment_status' => 'unpaid']), 'checkout.session.async_payment_failed')->assertOk();

        $this->assertSame(Invoice::STATUS_FAILED, $invoice->fresh()->status);
    }

    #[DataProvider('closedStatuses')]
    public function test_async_payment_failed_does_not_reopen_closed_invoice(string $status): void
    {
        $invoice = $this->pendingInvoice(['status' => $status]);

        $this->postStripeEvent($this->checkoutSession($invoice, ['payment_status' => 'unpaid']), 'checkout.session.async_payment_failed')->assertOk();

        $this->assertSame($status, $invoice->fresh()->status);
    }

    public static function closedStatuses(): array
    {
        return ['cancelled' => [Invoice::STATUS_CANCELLED], 'refunded' => [Invoice::STATUS_REFUNDED]];
    }

    public function test_matching_session_pays_invoice(): void
    {
        $invoice = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($invoice, ['currency' => 'EUR']))->assertOk();

        $fresh = $invoice->fresh();
        $this->assertSame(Invoice::STATUS_PAID, $fresh->status);
        $this->assertSame('pi_test_proof', $fresh->external_id);
    }

    public function test_a_session_paid_after_the_payer_came_back_without_paying_pays_invoice(): void
    {
        $invoice = $this->pendingInvoice();

        $this->actingAs($invoice->customer)->get(route('gateways.cancel', ['invoice' => $invoice->uuid, 'gateway' => 'stripe']))->assertRedirect(route('front.invoices.show', $invoice));
        $this->postStripeEvent($this->checkoutSession($invoice))->assertOk();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_async_payment_succeeded_pays_invoice(): void
    {
        $invoice = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($invoice), 'checkout.session.async_payment_succeeded')->assertOk();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_exclusive_tax_added_by_stripe_still_pays_invoice(): void
    {
        $invoice = $this->pendingInvoice(['total' => 120, 'subtotal' => 100, 'tax' => 20]);

        $this->postStripeEvent($this->checkoutSession($invoice, ['amount_subtotal' => 12000, 'amount_total' => 14400]))->assertOk();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_session_paid_without_the_tax_keeps_invoice_pending(): void
    {
        $invoice = $this->pendingInvoice(['total' => 120, 'subtotal' => 100, 'tax' => 20]);
        Log::spy();

        $this->postStripeEvent($this->checkoutSession($invoice, ['amount_subtotal' => 12000, 'amount_total' => 10000]))->assertOk();

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['amount'] === '100.00' && $context['external_id'] === 'pi_test_proof')->once();
    }

    public function test_decimal_total_is_rounded_not_truncated(): void
    {
        $invoice = $this->pendingInvoice(['total' => 19.99, 'subtotal' => 19.99]);

        $this->postStripeEvent($this->checkoutSession($invoice, ['amount_subtotal' => 1999, 'amount_total' => 1999]))->assertOk();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_replay_on_paid_invoice_skips_side_effects(): void
    {
        $invoice = $this->pendingInvoice(['status' => Invoice::STATUS_PAID, 'external_id' => 'pi_original']);
        $client = $this->fakeStripePaymentIntent(10000);

        $this->postStripeEvent($this->checkoutSession($invoice))->assertOk();

        $fresh = $invoice->fresh();
        $this->assertSame(Invoice::STATUS_PAID, $fresh->status);
        $this->assertSame('pi_original', $fresh->external_id);
        $this->assertSame([], $client->requests);
    }

    public function test_invalid_signature_is_rejected(): void
    {
        $invoice = $this->pendingInvoice();
        $this->setEnvValue('STRIPE_WEBHOOK_SECRET', 'whsec_proof_secret');

        $this->call('POST', '/gateways/stripe/notification', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => 't='.time().',v1=invalid',
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['type' => 'checkout.session.completed']))->assertStatus(400);

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }
}
