<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Stancer\Config as StancerConfig;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

/**
 * A provider that took money the invoice cannot use (cancelled, already paid, other amount) is never ignored in silence:
 * staff find the payment in the history of the invoice, whatever the gateway.
 */
class UnappliedPaymentHistoryTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        $this->customer = Customer::factory()->create();
        $this->customer->markEmailAsVerified();
    }

    /** The invoice was opened at the gateway, whose payment page is still open. */
    private function invoiceAt(string $gateway, array $attributes = []): Invoice
    {
        $this->createGateway($gateway);

        return $this->createInvoice($attributes + ['paymethod' => $gateway, 'external_id' => 'ref_1'], $this->customer);
    }

    /** The provider says that $amount was paid, the way each gateway learns it. */
    private function payAt(string $gateway, Invoice $invoice, float $amount = 100.0): \Illuminate\Testing\TestResponse
    {
        foreach (['SUMUP_API_KEY' => 'sup', 'SQUARE_ACCESS_TOKEN' => 'sq', 'STANCER_SECRET_KEY' => 'stest_historyhistoryhistory000', 'STANCER_PUBLIC_KEY' => 'ptest_historyhistoryhistory000', 'PAYPAL_EMAIL' => 'shop@merchant.example'] as $key => $value) {
            $this->setEnvValue($key, $value);
        }
        Http::fake([
            '*/v0.1/checkouts/ref_1' => Http::response(['id' => 'ref_1', 'status' => 'PAID', 'amount' => $amount, 'currency' => 'EUR', 'transaction_id' => 'payment_1']),
            '*/online-checkout/payment-links/ref_1' => Http::response(['payment_link' => ['id' => 'ref_1', 'order_id' => 'ord_1']]),
            '*/orders/ord_1' => Http::response(['order' => ['id' => 'ord_1', 'state' => 'COMPLETED', 'total_money' => ['amount' => (int) ($amount * 100), 'currency' => 'EUR']]]),
            '*paypal.com*' => Http::response('VERIFIED'),
            '*' => Http::response([], 404),
        ]);
        $stancer = new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'ref_1', 'status' => 'captured', 'response' => '00', 'amount' => (int) ($amount * 100), 'currency' => 'eur'])),
        ]))]);
        $this->app->bind(StancerConfig::class, fn ($app, array $params) => (new StancerConfig($params['keys']))->setHttpClient($stancer));
        if ($gateway === 'mollie') {
            $this->fakeMolliePayment($invoice, number_format($amount, 2, '.', ''));

            return $this->post('/gateways/mollie/notification', ['id' => 'tr_proof']);
        }
        if ($gateway === 'stripe') {
            $this->fakeStripePaymentIntent((int) ($amount * 100));

            return $this->postStripeEvent(['payment_status' => 'paid', 'payment_intent' => 'pi_test_proof', 'currency' => 'eur', 'amount_subtotal' => (int) ($amount * 100), 'amount_total' => (int) ($amount * 100), 'metadata' => ['invoice_id' => $invoice->id]]);
        }
        if ($gateway === 'paypal_method') {
            return $this->post('/gateways/paypal_method/notification', ['txn_id' => 'txn_ipn', 'mc_gross' => number_format($amount, 2, '.', ''), 'mc_fee' => '0.50', 'mc_currency' => 'EUR', 'payment_status' => 'Completed', 'receiver_email' => 'shop@merchant.example', 'custom' => $invoice->id]);
        }

        return $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => $gateway]));
    }

    private function history(Invoice $invoice, string $event): array
    {
        return InvoiceLog::where('invoice_id', $invoice->id)->where('status', $event)->get()->map(fn (InvoiceLog $log) => $log->context)->all();
    }

    /** @return array<string, array{string, string}> the gateway and the reference staff can look for */
    public static function gateways(): array
    {
        return [
            'SumUp' => ['sumup', 'payment_1'],
            'Square' => ['square', 'ref_1'],
            'Stancer' => ['stancer', 'ref_1'],
            'Mollie' => ['mollie', 'tr_proof'],
            'Stripe' => ['stripe', 'pi_test_proof'],
            'PayPal' => ['paypal_method', 'txn_ipn'],
        ];
    }

    #[DataProvider('gateways')]
    public function test_a_payment_received_for_a_cancelled_invoice_is_in_its_history(string $gateway, string $reference): void
    {
        $invoice = $this->invoiceAt($gateway);
        $invoice->cancel(false);

        $response = $this->payAt($gateway, $invoice);
        $this->payAt($gateway, $invoice);

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertEquals([['gateway' => $gateway, 'external_id' => $reference, 'amount' => '100.00 EUR']], $this->history($invoice, InvoiceLog::EXTRA_PAYMENT));
        if (in_array($gateway, ['sumup', 'square', 'stancer'], true)) {
            $response->assertSessionHas('error', __('client.invoices.payment_not_applied'));
        }
    }

    #[DataProvider('gateways')]
    public function test_a_payment_of_another_amount_is_in_the_history_of_the_invoice(string $gateway, string $reference): void
    {
        $invoice = $this->invoiceAt($gateway);

        // A lower payment by Stripe is not lost either: it is kept as a part of the invoice.
        $paid = $gateway === 'stripe' ? 120.0 : 12.0;
        $response = $this->payAt($gateway, $invoice, $paid);
        $this->payAt($gateway, $invoice, $paid);

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertEquals([['gateway' => $gateway, 'external_id' => $reference, 'amount' => number_format($paid, 2).' EUR']], $this->history($invoice, InvoiceLog::PAYMENT_MISMATCH));
        $this->assertSame([], $this->history($invoice, InvoiceLog::EXTRA_PAYMENT));
        if (in_array($gateway, ['sumup', 'square', 'stancer'], true)) {
            $response->assertSessionHas('error', __('client.invoices.payment_not_applied'));
        }
    }

    #[DataProvider('gateways')]
    public function test_the_payment_that_settles_the_invoice_is_not_reported(string $gateway, string $reference): void
    {
        $invoice = $this->invoiceAt($gateway);

        $this->payAt($gateway, $invoice);
        $this->payAt($gateway, $invoice)->assertSessionMissing('error');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame($reference, $invoice->fresh()->external_id);
        $this->assertSame([], $this->history($invoice, InvoiceLog::EXTRA_PAYMENT));
        $this->assertSame([], $this->history($invoice, InvoiceLog::PAYMENT_MISMATCH));
    }

    /** Square and Stancer have one reference for the page and its payment: once paid, both read the same. */
    public static function gatewaysNamingEachPayment(): array
    {
        return array_diff_key(self::gateways(), ['Square' => 1, 'Stancer' => 1]);
    }

    #[DataProvider('gatewaysNamingEachPayment')]
    public function test_a_second_payment_of_a_paid_invoice_is_reported_and_leaves_its_reference(string $gateway): void
    {
        $invoice = $this->invoiceAt($gateway);
        // Settled by staff, or by another gateway, while the page was open. SumUp is asked with the reference of its page.
        $settledBy = $gateway === 'sumup' ? 'ref_1' : 'other_payment';
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'external_id' => $settledBy]);

        $this->payAt($gateway, $invoice);

        $this->assertSame($settledBy, $invoice->fresh()->external_id);
        $this->assertCount(1, $this->history($invoice, InvoiceLog::EXTRA_PAYMENT));
    }

    public function test_a_payment_that_arrives_while_another_one_settles_the_invoice_is_reported(): void
    {
        $invoice = $this->invoiceAt('stripe');
        $late = Invoice::find($invoice->id);
        $first = Invoice::find($invoice->id);
        $first->external_id = 'first';
        $this->assertTrue($first->complete());

        $late->external_id = 'second';
        $this->assertFalse($late->complete());

        $this->assertSame('first', $invoice->fresh()->external_id);
        $this->assertSame('second', $this->history($invoice, InvoiceLog::EXTRA_PAYMENT)[0]['external_id']);

        // A gateway of an extension may save its reference before it announces the payment.
        $late->update(['external_id' => 'third']);
        $this->assertFalse($late->complete());

        $this->assertSame('first', $invoice->fresh()->external_id);
        $this->assertSame(['second', 'third'], array_column($this->history($invoice, InvoiceLog::EXTRA_PAYMENT), 'external_id'));
    }

    public function test_a_paypal_payment_is_reported_when_the_customer_chose_another_method_since(): void
    {
        $this->createGateway('paypal_method');
        $invoice = $this->invoiceAt('stripe');

        $this->payAt('paypal_method', $invoice)->assertOk();

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertCount(1, $this->history($invoice, InvoiceLog::PAYMENT_MISMATCH));
    }

    public function test_a_payment_not_confirmed_yet_is_known_until_the_provider_answers(): void
    {
        $session = fn (Invoice $invoice, string $status) => ['payment_status' => $status, 'payment_intent' => 'pi_test_proof', 'currency' => 'eur', 'amount_subtotal' => 10000, 'metadata' => ['invoice_id' => $invoice->id]];
        $invoice = $this->invoiceAt('stripe');

        $this->postStripeEvent(['amount_subtotal' => 1200] + $session($invoice, 'unpaid'))->assertOk();
        $this->assertFalse($invoice->fresh()->hasPaymentInProgress(), 'not the amount of the invoice');
        $this->postStripeEvent($session($invoice, 'unpaid'))->assertOk();
        $this->assertTrue($invoice->fresh()->hasPaymentInProgress());
        $this->assertSame([], $this->history($invoice, InvoiceLog::PAYMENT_MISMATCH));

        $this->postStripeEvent($session($invoice, 'unpaid'), 'checkout.session.async_payment_failed')->assertOk();
        $this->assertFalse($invoice->fresh()->hasPaymentInProgress());

        $this->setEnvValue('PAYPAL_EMAIL', 'shop@merchant.example');
        Http::fake(['*paypal.com*' => Http::response('VERIFIED')]);
        $paypal = $this->invoiceAt('paypal_method', ['external_id' => null]);
        $notify = fn (string $status, string $amount = '100.00') => $this->post('/gateways/paypal_method/notification', ['txn_id' => 'txn_ipn', 'mc_gross' => $amount, 'mc_currency' => 'EUR', 'payment_status' => $status, 'receiver_email' => 'shop@merchant.example', 'custom' => $paypal->id])->assertOk();
        $notify('Pending', '0.01');
        $this->assertFalse($paypal->fresh()->hasPaymentInProgress(), 'anybody can send one cent for the invoice of somebody else');
        $notify('Pending');
        $this->assertTrue($paypal->fresh()->hasPaymentInProgress());
        $notify('Failed');
        $this->assertFalse($paypal->fresh()->hasPaymentInProgress());
    }
}
