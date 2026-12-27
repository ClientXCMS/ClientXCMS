<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            'metadata' => ['invoice_id' => (string) $invoice->id],
        ], $overrides);
    }

    private function pendingInvoice(array $attributes = []): Invoice
    {
        $this->createGateway('stripe');
        $this->fakeStripePaymentIntent(10000);

        return $this->createInvoice(array_merge(['total' => 100, 'subtotal' => 100], $attributes));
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

    public function test_async_payment_succeeded_pays_invoice(): void
    {
        $invoice = $this->pendingInvoice();

        $this->postStripeEvent($this->checkoutSession($invoice), 'checkout.session.async_payment_succeeded')->assertOk();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_a_session_opened_with_the_tax_on_top_still_pays_its_invoice(): void
    {
        $invoice = $this->pendingInvoice(['total' => 120, 'subtotal' => 100, 'tax' => 20]);

        $this->postStripeEvent($this->checkoutSession($invoice, ['amount_subtotal' => 12000, 'amount_total' => 14400]))->assertOk();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    private function taxedInvoice(bool $issued): Invoice
    {
        $invoice = $this->pendingInvoice(['total' => 120, 'subtotal' => 100, 'tax' => 20]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => 120, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 20]);
        $invoice->forceFill(['issued_at' => $issued ? now() : null])->saveQuietly();

        return $invoice;
    }

    private function partialPayments(Invoice $invoice): array
    {
        return InvoiceLog::where('invoice_id', $invoice->id)->where('status', 'partial_payment')->get()->pluck('context')->all();
    }

    #[TestWith([12000, true])]
    #[TestWith([12000, false])]
    #[TestWith([10000, true])]
    public function test_a_session_paid_without_the_tax_leaves_the_rest_of_the_invoice_due(int $subtotal, bool $issued): void
    {
        $invoice = $this->taxedInvoice($issued);
        $session = $this->checkoutSession($invoice, ['amount_subtotal' => $subtotal, 'amount_total' => 10000]);

        $this->postStripeEvent($session)->assertOk();
        // Stripe announces the same payment again when an answer gets lost.
        $this->postStripeEvent($session)->assertOk();

        $fresh = $invoice->fresh();
        $this->assertSame([Invoice::STATUS_PENDING, 100.0, 20.0], [$fresh->status, (float) $fresh->balance, $fresh->amountDue()]);
        $this->assertEquals([['gateway' => 'stripe', 'external_id' => 'pi_test_proof', 'amount' => '100.00 EUR']], $this->partialPayments($invoice));
    }

    public function test_the_rest_of_an_invoice_is_settled_by_another_payment_and_never_by_the_first_one(): void
    {
        $invoice = $this->taxedInvoice(true);
        $half = $this->checkoutSession($invoice, ['amount_subtotal' => 6000, 'amount_total' => 6000, 'payment_intent' => 'pi_first']);

        $this->postStripeEvent($half)->assertOk();
        $this->postStripeEvent($half)->assertOk();
        $this->assertSame([Invoice::STATUS_PENDING, 60.0], [$invoice->fresh()->status, $invoice->fresh()->amountDue()]);

        $this->postStripeEvent(['payment_intent' => 'pi_test_proof'] + $half)->assertOk();
        $this->assertSame([Invoice::STATUS_PAID, 'pi_test_proof'], [$invoice->fresh()->status, $invoice->fresh()->external_id]);

        $this->postStripeEvent($half)->assertOk();
        $this->assertSame(0, InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::EXTRA_PAYMENT)->count());
    }

    #[DataProvider('closedStatuses')]
    public function test_a_lower_payment_does_not_change_a_closed_invoice(string $status): void
    {
        $invoice = $this->pendingInvoice(['status' => $status]);

        $this->postStripeEvent($this->checkoutSession($invoice, ['amount_total' => 8000]))->assertOk();

        $this->assertSame([$status, 0.0], [$invoice->fresh()->status, (float) $invoice->fresh()->balance]);
        $this->assertSame([], $this->partialPayments($invoice));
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
