<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mollie\Api\MollieApiClient;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\FakeMollieHttpAdapter;
use Tests\Fixtures\Gateway\FakeStripeHttpClient;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class PaymentOfItsCheckoutTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private const SHOP = 'https://shop.example.com';

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::SHOP]);
        $this->createGateway('stripe');
        $this->createGateway('mollie');
        $this->invoice = $this->createInvoice(['paymethod' => 'stripe']);
        $this->fakeStripePaymentIntent(10000);
    }

    public function test_a_stripe_checkout_settles_the_invoice_it_was_created_for(): void
    {
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_proof');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_proof');
        $stripe = new FakeStripeHttpClient(['object' => 'checkout.session', 'id' => 'cs_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_1']);
        ApiRequestor::setHttpClient($stripe);
        Gateway::where('uuid', 'stripe')->sole()->createPayment($this->invoice, Request::create('/'));
        $session = collect($stripe->requests)->last(fn (array $request) => str_ends_with($request[1], '/checkout/sessions'))[2];
        $this->fakeStripePaymentIntent(10000);

        $this->announceStripe($session['metadata'], null);

        $this->assertSame([Invoice::STATUS_PAID, 1], $this->state());
    }

    /** A checkout opened before the update tells its shop by its return address. */
    #[TestWith([self::SHOP])]
    #[TestWith(['http://localhost'])]
    public function test_a_stripe_checkout_opened_before_the_update_settles_its_invoice(string $shop): void
    {
        $this->announceStripe(['user_id' => (string) $this->invoice->customer_id], $shop.$this->returnPath());

        $this->assertSame([Invoice::STATUS_PAID, 1], $this->state());
    }

    #[TestWith(['checkout.session.completed', 'paid'])]
    #[TestWith(['checkout.session.async_payment_succeeded', 'paid'])]
    #[TestWith(['checkout.session.async_payment_failed', 'unpaid'])]
    public function test_a_stripe_checkout_leaves_every_other_invoice_as_it_is(string $type, string $payment): void
    {
        $user = (string) $this->invoice->customer_id;
        $uuid = $this->invoice->uuid;
        $address = self::SHOP.$this->returnPath();

        foreach ([Invoice::STATUS_PENDING, Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED] as $status) {
            Invoice::whereKey($this->invoice->id)->update(['status' => $status]);
            foreach ([
                [[], null],
                [['user_id' => $user], null],
                [['user_id' => $user], 'https://other.example.com'.$this->returnPath()],
                [['user_id' => $user], $address.'/more'],
                [['user_id' => $user], str_replace($uuid, 'another-invoice', $address)],
                [['user_id' => '0'], $address],
                [['invoice_uuid' => 'another-invoice', 'shop' => self::SHOP, 'user_id' => $user], null],
            ] as [$metadata, $returnAddress]) {
                $this->announceStripe($metadata, $returnAddress, $type, $payment);
                $this->assertSame([$status, 0], $this->state(), json_encode([$metadata, $returnAddress]));
            }
        }
    }

    /** The address of the shop can change while the customer pays. */
    #[TestWith([['shop' => 'https://other.example.com'], 'paid', 1])]
    #[TestWith([['shop' => 'https://other.example.com'], 'unpaid', 0])]
    #[TestWith([[], 'paid', 1])]
    public function test_a_stripe_checkout_opened_under_another_address_is_to_check(array $shop, string $payment, int $lines): void
    {
        foreach ([Invoice::STATUS_PENDING, Invoice::STATUS_CANCELLED] as $status) {
            Invoice::whereKey($this->invoice->id)->update(['status' => $status]);
            $this->announceStripe(['invoice_uuid' => $this->invoice->uuid] + $shop, 'https://other.example.com'.$this->returnPath(), payment: $payment);

            $this->assertSame([$status, $lines], $this->state());
        }

        $contexts = $this->invoice->logs()->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->get()->map(fn (InvoiceLog $log) => [$log->context['gateway'], $log->context['external_id'], $log->context['amount'], $log->context['currency']])->all();
        $this->assertSame($lines === 0 ? [] : [['stripe', 'pi_test_proof', '100.00', 'EUR']], $contexts);
    }

    public function test_a_payment_refused_by_stripe_leaves_a_deleted_invoice_as_it_is(): void
    {
        $this->invoice->delete();

        $this->announceStripe(['invoice_uuid' => $this->invoice->uuid, 'shop' => self::SHOP], null, 'checkout.session.async_payment_failed', 'unpaid');

        $this->assertSame(Invoice::STATUS_PENDING, Invoice::withTrashed()->find($this->invoice->id)->status);
        $this->assertSame([InvoiceLog::DELETE_INVOICE], $this->invoice->logs()->pluck('status')->all());
    }

    public function test_a_mollie_payment_settles_the_invoice_it_was_created_for(): void
    {
        $adapter = $this->fakeMollie(['status' => 'open', '_links' => ['checkout' => ['href' => 'https://www.mollie.com/checkout/x', 'type' => 'text/html']]]);
        Gateway::where('uuid', 'mollie')->sole()->createPayment($this->invoice, Request::create('/'));

        $this->announceMollie($adapter->bodies[0]['metadata'], null)->assertOk();

        $this->assertSame([Invoice::STATUS_PAID, 1], $this->state());
    }

    #[TestWith([self::SHOP])]
    #[TestWith(['http://localhost'])]
    public function test_a_mollie_payment_opened_before_the_update_settles_its_invoice(string $shop): void
    {
        $this->announceMollie(['customer_id' => $this->invoice->customer_id], $shop.'/gateways/mollie/notification')->assertOk();

        $this->assertSame([Invoice::STATUS_PAID, 1], $this->state());
    }

    public function test_a_mollie_payment_leaves_every_other_invoice_as_it_is(): void
    {
        $customer = $this->invoice->customer_id;
        foreach ([Invoice::STATUS_PENDING, Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED] as $status) {
            Invoice::whereKey($this->invoice->id)->update(['status' => $status]);
            foreach ([
                [['invoice_uuid' => 'another-invoice', 'customer_id' => $customer], self::SHOP.'/gateways/mollie/notification'],
                [['customer_id' => $customer], 'https://other.example.com/gateways/mollie/notification'],
                [['customer_id' => $customer], null],
                [['customer_id' => 0], self::SHOP.'/gateways/mollie/notification'],
            ] as [$metadata, $address]) {
                $this->announceMollie($metadata, $address)->assertNotFound();
                $this->assertSame([$status, 0], $this->state(), json_encode([$metadata, $address]));
            }
        }
    }

    private function announceStripe(array $metadata, ?string $returnAddress, string $type = 'checkout.session.completed', string $payment = 'paid'): void
    {
        $this->postStripeEvent([
            'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_status' => $payment, 'payment_intent' => 'pi_test_proof',
            'success_url' => $returnAddress, 'metadata' => ['invoice_id' => (string) $this->invoice->id] + $metadata,
        ], $type)->assertOk();
    }

    private function announceMollie(array $metadata, ?string $webhook)
    {
        $this->fakeMollie(['status' => 'paid', 'paidAt' => now()->toIso8601String(), 'amount' => ['value' => '100.00', 'currency' => 'EUR'], 'webhookUrl' => $webhook, 'metadata' => ['invoice_id' => $this->invoice->id] + $metadata]);

        return $this->post('/gateways/mollie/notification', ['id' => 'tr_1']);
    }

    private function fakeMollie(array $payment): FakeMollieHttpAdapter
    {
        $this->setEnvValue('MOLLIE_KEY', 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $client = new MollieApiClient($adapter = new FakeMollieHttpAdapter(['resource' => 'payment', 'id' => 'tr_1'] + $payment));
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);

        return $adapter;
    }

    private function returnPath(): string
    {
        return '/gateways/'.$this->invoice->uuid.'/stripe/return';
    }

    /** @return array{0: string, 1: int} the status of the invoice and what its history says of payments */
    private function state(): array
    {
        return [$this->invoice->fresh()->status, $this->invoice->logs()->whereIn('status', [InvoiceLog::PAID_INVOICE, InvoiceLog::FAILED_INVOICE, ...InvoiceLog::PAYMENTS_TO_CHECK])->count()];
    }
}
