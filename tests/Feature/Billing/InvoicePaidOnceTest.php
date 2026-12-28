<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class InvoicePaidOnceTest extends TestCase
{
    use GatewayTestHelpers, RefreshDatabase;

    private Customer $customer;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        Notification::fake();
        Storage::fake('local');
        foreach (['balance', 'stripe', 'mollie'] as $uuid) {
            $this->createGateway($uuid);
        }
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->invoice = $this->createInvoice(['paymethod' => 'balance'], $this->customer)->refresh();
    }

    public function test_the_balance_gateway_gives_the_debit_back_when_another_payment_settled_the_invoice(): void
    {
        $this->settledByStripeDuringTheDebit();

        $this->payWithBalanceGateway($this->invoice);

        $this->assertInvoice(['status' => Invoice::STATUS_PAID, 'paymethod' => 'stripe', 'external_id' => 'pi_first']);
        $this->assertCustomerHas(100);
        $this->assertSame([], $this->extraPayments());
    }

    public function test_the_credit_applied_to_the_invoice_is_given_back_when_another_payment_settled_it(): void
    {
        $this->settledByStripeDuringTheDebit();

        $this->assertFalse($this->invoice->addBalance(100));

        $this->assertInvoice(['status' => Invoice::STATUS_PAID, 'paymethod' => 'stripe']);
        $this->assertCustomerHas(100);
    }

    public function test_the_debit_is_kept_when_a_failure_follows_the_payment(): void
    {
        Event::listen(InvoiceCompleted::class, fn () => throw new \RuntimeException('delivery'));

        try {
            $this->payWithBalanceGateway($this->invoice);
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('delivery', $e->getMessage());
        }

        $this->assertInvoice(['status' => Invoice::STATUS_PAID]);
        $this->assertCustomerHas(0);
    }

    public function test_a_second_click_leaves_the_invoice_paid(): void
    {
        $second = Invoice::findOrFail($this->invoice->id);

        $this->payWithBalanceGateway($this->invoice);
        $this->payWithBalanceGateway($second);

        $this->assertInvoice(['status' => Invoice::STATUS_PAID]);
        $this->assertCustomerHas(0);
    }

    public function test_the_balance_gateway_still_fails_the_invoice_without_enough_balance(): void
    {
        $this->customer->forceFill(['balance' => 10])->saveQuietly();

        $this->payWithBalanceGateway($this->invoice->fresh());

        $this->assertInvoice(['status' => Invoice::STATUS_FAILED]);
        $this->assertCustomerHas(10);
    }

    public function test_the_balance_gateway_takes_only_what_a_part_payment_left(): void
    {
        $this->invoice->forceFill(['issued_at' => now()])->saveQuietly();
        $stale = Invoice::findOrFail($this->invoice->id);
        $this->assertTrue(Invoice::findOrFail($this->invoice->id)->addBalance(40));
        $this->customer->fresh()->addFund(100);

        $this->payWithBalanceGateway($stale);

        $this->assertInvoice(['status' => Invoice::STATUS_PAID]);
        $this->assertCustomerHas(100);
    }

    public function test_another_stripe_payment_of_a_paid_invoice_is_recorded_once(): void
    {
        $this->settle('stripe', 'pi_first');

        $this->postStripeEvent($this->stripeSession('pi_second'))->assertOk();
        $this->postStripeEvent($this->stripeSession('pi_second'))->assertOk();

        $this->assertSame([['gateway' => 'stripe', 'external_id' => 'pi_second']], $this->extraPayments());
        $this->assertInvoice(['status' => Invoice::STATUS_PAID, 'external_id' => 'pi_first']);
        $this->assertTrue(Lang::has('admin.invoices.show.logs.statuses.'.InvoiceLog::EXTRA_PAYMENT, 'fr'));
    }

    public function test_the_same_stripe_payment_announced_again_is_not_another_payment(): void
    {
        $this->settle('stripe', 'pi_first');

        $this->postStripeEvent($this->stripeSession('pi_first'))->assertOk();

        $this->assertSame([], $this->extraPayments());
    }

    public function test_an_unpaid_stripe_session_on_a_paid_invoice_is_not_a_payment(): void
    {
        $this->settle('balance', null);

        $this->postStripeEvent(['payment_status' => 'unpaid'] + $this->stripeSession('pi_second'))->assertOk();

        $this->assertSame([], $this->extraPayments());
    }

    public function test_another_mollie_payment_of_a_paid_invoice_is_recorded(): void
    {
        $this->settle('stripe', 'pi_first');

        $this->mollieNotifies(paid: true);

        $this->assertSame([['gateway' => 'mollie', 'external_id' => 'tr_proof']], $this->extraPayments());
        $this->assertInvoice(['external_id' => 'pi_first', 'paymethod' => 'stripe']);
    }

    public function test_an_abandoned_mollie_payment_leaves_the_paid_invoice_untouched(): void
    {
        $this->settle('stripe', 'pi_first');

        $this->mollieNotifies(paid: false);

        $this->assertSame([], $this->extraPayments());
        $this->assertInvoice(['external_id' => 'pi_first']);
    }

    public function test_the_same_mollie_payment_announced_again_is_not_another_payment(): void
    {
        $this->mollieNotifies(paid: true);
        $this->mollieNotifies(paid: true);

        $this->assertInvoice(['status' => Invoice::STATUS_PAID, 'external_id' => 'tr_proof']);
        $this->assertSame([], $this->extraPayments());
    }

    public function test_two_confirmations_at_the_same_time_keep_the_first_and_record_the_other(): void
    {
        [$first, $second, $replay] = [Invoice::find($this->invoice->id), Invoice::find($this->invoice->id), Invoice::find($this->invoice->id)];
        $first->update(['paymethod' => 'stripe', 'external_id' => 'pi_first']);
        $replay->update(['paymethod' => 'stripe', 'external_id' => 'pi_first']);
        $second->update(['paymethod' => 'mollie', 'external_id' => 'tr_second']);

        $first->complete();
        $replay->complete();
        $second->complete();

        $this->assertSame([['gateway' => 'mollie', 'external_id' => 'tr_second']], $this->extraPayments());
        $this->assertInvoice(['status' => Invoice::STATUS_PAID, 'external_id' => 'pi_first']);
    }

    public function test_a_card_payment_confirmed_while_the_balance_settles_the_invoice_is_recorded(): void
    {
        $card = Invoice::findOrFail($this->invoice->id);
        $this->payWithBalanceGateway($this->invoice);

        $card->update(['external_id' => 'pi_card']);
        $card->complete();

        $this->assertSame(['pi_card'], array_column($this->extraPayments(), 'external_id'));
        $this->assertCustomerHas(0);
    }

    public function test_an_invoice_paid_before_the_journal_kept_the_references_is_compared_with_its_own(): void
    {
        $this->invoice->forceFill(['status' => Invoice::STATUS_PAID, 'external_id' => 'pi_old'])->saveQuietly();

        $this->postStripeEvent($this->stripeSession('pi_old'))->assertOk();
        Invoice::find($this->invoice->id)->complete();
        $this->assertSame([], $this->extraPayments());

        $this->postStripeEvent($this->stripeSession('pi_new'))->assertOk();
        $invoice = $this->invoice->fresh();
        $invoice->update(['external_id' => 'tr_new']);
        $invoice->complete();
        $this->assertSame(['pi_new', 'tr_new'], array_column($this->extraPayments(), 'external_id'));
        $this->assertInvoice(['external_id' => 'pi_old']);
    }

    public function test_an_invoice_marked_as_paid_by_the_team_keeps_the_reference_of_the_payment_received_since(): void
    {
        $this->invoice->complete(false, allowClosed: true);

        $late = $this->invoice->fresh();
        $late->update(['external_id' => 'pi_late']);
        $late->complete();

        $this->assertSame(['pi_late'], array_column($this->extraPayments(), 'external_id'));
        $this->assertInvoice(['external_id' => 'pi_late']);
    }

    public function test_the_team_marking_a_paid_invoice_as_paid_is_not_a_payment(): void
    {
        $this->settle('stripe', 'pi_first');

        $invoice = $this->invoice->fresh();
        $invoice->update(['external_id' => 'corrected by the team']);
        $invoice->complete(false, allowClosed: true);

        $this->assertSame([], $this->extraPayments());
    }

    private function payWithBalanceGateway(Invoice $invoice): void
    {
        $invoice->gateway->paymentType()->processPayment($invoice, $invoice->gateway, request(), $this->createStub(\App\DTO\Core\Gateway\GatewayUriDTO::class));
    }

    private function settledByStripeDuringTheDebit(): void
    {
        $this->invoice->update(['external_id' => 'ctx-balance']);
        $settled = false;
        ActionLog::created(function () use (&$settled) {
            if (! $settled) {
                $settled = true;
                $this->settle('stripe', 'pi_first');
            }
        });
    }

    private function settle(string $gateway, ?string $reference): void
    {
        $invoice = $this->invoice->fresh();
        $invoice->update(['paymethod' => $gateway, 'external_id' => $reference]);
        $invoice->complete();
    }

    private function mollieNotifies(bool $paid): void
    {
        $this->fakeMolliePayment($this->invoice, '100.00', $paid);
        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();
    }

    private function stripeSession(string $payment): array
    {
        return [
            'metadata' => ['invoice_id' => $this->invoice->id, 'user_id' => $this->customer->id],
            'payment_status' => 'paid', 'payment_intent' => $payment, 'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur',
        ];
    }

    private function extraPayments(): array
    {
        return InvoiceLog::where('invoice_id', $this->invoice->id)->where('status', 'extra_payment')->orderBy('id')->get()
            ->map(fn (InvoiceLog $log) => ['gateway' => $log->context['gateway'], 'external_id' => $log->context['external_id']])->all();
    }

    private function assertInvoice(array $expected): void
    {
        $this->assertEquals($expected, $this->invoice->fresh()->only(array_keys($expected)));
    }

    private function assertCustomerHas(float $balance): void
    {
        $this->assertEqualsWithDelta($balance, (float) $this->customer->fresh()->balance, 0.001);
    }
}
