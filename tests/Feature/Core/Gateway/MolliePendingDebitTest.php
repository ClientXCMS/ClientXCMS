<?php

namespace Tests\Feature\Core\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Core\Gateway\MollieType;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\MollieApiClient;
use Tests\Fixtures\Gateway\FakeMollieHttpAdapter;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class MolliePendingDebitTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private FakeMollieHttpAdapter $mollie;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createGateway(MollieType::UUID);
        $this->setEnvValue('MOLLIE_KEY', 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->mollie = new FakeMollieHttpAdapter([], [
            'GET /customers/cst_owner/mandates' => ['count' => 1, '_embedded' => ['mandates' => [[
                'resource' => 'mandate', 'id' => 'mdt_owner', 'status' => 'valid', 'method' => 'creditcard',
                'details' => ['cardNumber' => '4242', 'cardExpiryDate' => '2030-12-31', 'consumerName' => 'Owner'],
            ]]], '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/customers/cst_owner/mandates', 'type' => 'application/hal+json']]],
            'POST /payments' => fn (array $body) => $this->payment('tr_new', 'pending', 'recurring'),
        ]);
        $client = new MollieApiClient($this->mollie);
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);
        $this->customer = Customer::factory()->create();
        $this->customer->attachMetadata('mollie_customer_id', 'cst_owner');
        $this->mollie->customer('cst_owner', $this->customer->id);
    }

    private function payment(string $id, string $status, string $sequence): array
    {
        return ['resource' => 'payment', 'id' => $id, 'status' => $status, 'sequenceType' => $sequence, 'paidAt' => null];
    }

    private function pay(Invoice $invoice)
    {
        return $this->actingAs($this->customer)->post(route('front.payment-methods.pay', $invoice), ['paymentmethod' => 'mdt_owner']);
    }

    private function createdPayments(): int
    {
        return count($this->mollie->bodiesSentTo('POST', '/payments'));
    }

    public function test_a_pending_debit_is_neither_announced_as_paid_nor_repeated(): void
    {
        $invoice = $this->createInvoice([], $this->customer);
        $this->mollie->routes['GET /payments/tr_new'] = $this->payment('tr_new', 'pending', 'recurring');

        foreach (range(1, 2) as $try) {
            $this->pay($invoice)->assertSessionHas('success', __('client.invoices.payment_pending'));
            $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
            $this->assertSame(1, $this->createdPayments());
        }
        $this->assertNotSame('client.invoices.payment_pending', __('client.invoices.payment_pending'));

        // The debit counts as money on its way until Mollie says that it failed.
        $this->assertTrue($invoice->fresh()->hasPaymentInProgress());
        $this->mollie->routes['GET /payments/tr_new'] = ['metadata' => ['invoice_id' => $invoice->id, 'invoice_uuid' => $invoice->uuid]] + $this->payment('tr_new', 'failed', 'recurring');
        $this->post(route('gateways.notification', ['gateway' => 'mollie']), ['id' => 'tr_new'])->assertOk();
        $this->assertFalse($invoice->fresh()->hasPaymentInProgress());
    }

    public function test_a_failed_debit_an_abandoned_checkout_or_an_unknown_payment_does_not_block_a_new_debit(): void
    {
        $this->mollie->routes['GET /payments/tr_failed'] = $this->payment('tr_failed', 'failed', 'recurring');
        $this->mollie->routes['GET /payments/tr_open'] = $this->payment('tr_open', 'open', 'oneoff');
        $this->mollie->routes['GET /payments/tr_unknown'] = fn () => throw new ApiException('Not found', 404);

        foreach (['tr_failed', 'tr_open', 'tr_unknown', 'PAYPAL-1'] as $i => $reference) {
            $this->pay($this->createInvoice(['external_id' => $reference], $this->customer));
            $this->assertSame($i + 1, $this->createdPayments(), $reference);
        }
    }

    public function test_a_debit_is_not_repeated_after_another_payment_was_started_and_left(): void
    {
        $invoice = $this->createInvoice([], $this->customer);
        $this->mollie->routes['GET /payments/tr_new'] = $this->payment('tr_new', 'pending', 'recurring');
        $this->mollie->routes['GET /payments/tr_left'] = $this->payment('tr_left', 'open', 'oneoff');
        $this->pay($invoice);
        // What opening the normal checkout does: the reference of the invoice is the one of the new payment.
        $invoice->fresh()->update(['external_id' => 'tr_left']);

        $this->pay($invoice)->assertSessionHas('success', __('client.invoices.payment_pending'));
        $this->assertSame(1, $this->createdPayments());

        // Taken, but the notification did not arrive yet.
        $this->mollie->routes['GET /payments/tr_new'] = ['paidAt' => now()->toIso8601String()] + $this->payment('tr_new', 'paid', 'recurring');
        $this->pay($invoice)->assertSessionHas('success', __('client.invoices.payment_pending'));
        $this->assertSame(1, $this->createdPayments());

        $this->mollie->routes['GET /payments/tr_new'] = $this->payment('tr_new', 'failed', 'recurring');
        $this->pay($invoice);
        $this->assertSame(2, $this->createdPayments());
    }

    public function test_a_debit_of_an_earlier_version_is_known_by_the_reference_of_the_invoice(): void
    {
        $this->mollie->routes['GET /payments/tr_old'] = $this->payment('tr_old', 'pending', 'recurring');

        $this->pay($this->createInvoice(['external_id' => 'tr_old'], $this->customer))->assertSessionHas('success', __('client.invoices.payment_pending'));

        $this->assertSame(0, $this->createdPayments());
    }

    public function test_two_attempts_at_the_same_time_create_one_debit(): void
    {
        $invoice = $this->createInvoice([], $this->customer);
        $source = new PaymentMethodSourceDTO('mdt_owner', 'creditcard', '4242', '30', '12', $this->customer->id, MollieType::UUID);
        $lock = fn () => Cache::lock('mollie-debit:'.$invoice->id, 60);
        $this->mollie->routes['POST /payments'] = function () use ($lock) {
            $this->assertFalse($lock()->get());

            return ['paidAt' => now()->toIso8601String()] + $this->payment('tr_new', 'paid', 'recurring');
        };
        $loadedBefore = $invoice->fresh();

        $this->assertTrue(app(MollieType::class)->payInvoice($invoice, $source)->success);
        // The attempt that waited still holds the invoice as it was.
        $this->assertFalse(app(MollieType::class)->payInvoice($loadedBefore, $source)->success);
        $this->assertSame(1, $this->createdPayments());

        Sleep::fake(syncWithCarbon: true);
        $other = $this->createInvoice([], $this->customer);
        $busy = Cache::lock('mollie-debit:'.$other->id, 60);
        $busy->get();
        $this->assertFalse(app(MollieType::class)->payInvoice($other, $source)->success);
        $this->assertSame(1, $this->createdPayments());
    }

    public function test_a_direct_debit_mandate_is_listed_and_can_be_charged(): void
    {
        $this->mollie->routes['GET /customers/cst_owner/mandates']['_embedded']['mandates'][] = [
            'resource' => 'mandate', 'id' => 'mdt_sepa', 'status' => 'valid', 'method' => 'directdebit',
            'details' => ['consumerName' => 'Owner', 'consumerAccount' => 'BE68539007547034', 'consumerBic' => 'GKCCBEBB'],
        ];

        $this->actingAs($this->customer)->get(route('front.payment-methods.index'))->assertOk()->assertSee('•••• 4242')->assertSee('12/30')->assertSee('•••• 7034')->assertSee('-/-');
        $invoice = $this->createInvoice([], $this->customer);
        $this->post(route('front.payment-methods.pay', $invoice), ['paymentmethod' => 'mdt_sepa'])->assertSessionHas('success', __('client.invoices.payment_pending'));
        $this->assertSame('mdt_sepa', $this->mollie->bodiesSentTo('POST', '/payments')[0]['mandateId']);
    }
}
