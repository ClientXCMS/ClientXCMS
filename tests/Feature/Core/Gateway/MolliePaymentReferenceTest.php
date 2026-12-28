<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mollie\Api\MollieApiClient;
use Tests\Fixtures\Gateway\FakeMollieHttpAdapter;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class MolliePaymentReferenceTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createGateway('mollie');
        $this->setEnvValue('MOLLIE_KEY', 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
    }

    private function notify(Invoice $invoice, string $status, array $metadata = [])
    {
        $client = new MollieApiClient(new FakeMollieHttpAdapter([
            'resource' => 'payment', 'id' => 'tr_mollie', 'status' => $status, 'paidAt' => $status === 'paid' ? now()->toIso8601String() : null,
            'amount' => ['value' => '100.00', 'currency' => 'EUR'], 'metadata' => ['invoice_id' => $invoice->id] + $metadata,
        ]));
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);

        return $this->post('/gateways/mollie/notification', ['id' => 'tr_mollie']);
    }

    public function test_an_old_mollie_payment_does_not_replace_the_reference_of_a_paid_invoice(): void
    {
        $this->createGateway('paypal_method');
        $this->setEnvValue('PAYPAL_EMAIL', 'shop@merchant.example');
        Http::fake(['*paypal.com*' => Http::response('VERIFIED')]);
        $invoice = $this->createInvoice(['paymethod' => 'paypal_method', 'status' => Invoice::STATUS_PAID, 'external_id' => 'PAYPAL-1']);

        foreach (['expired', 'paid'] as $status) {
            $this->notify($invoice, $status)->assertOk();
            $this->assertSame('PAYPAL-1', $invoice->fresh()->external_id);
        }

        $this->post('/gateways/paypal_method/notification', [
            'receiver_email' => 'shop@merchant.example', 'custom' => $invoice->id, 'mc_currency' => 'EUR', 'mc_gross' => '-100.00',
            'txn_id' => 'PAYPAL-2', 'parent_txn_id' => 'PAYPAL-1', 'payment_status' => 'Reversed',
        ])->assertOk();
        $this->assertSame(Invoice::STATUS_REFUNDED, $invoice->fresh()->status);
    }

    public function test_a_payment_made_in_another_shop_does_not_settle_the_invoice_with_the_same_number(): void
    {
        $invoice = $this->createInvoice();

        $this->notify($invoice, 'paid', ['invoice_uuid' => 'uuid-of-the-other-shop'])->assertNotFound();
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);

        $this->notify($invoice, 'paid', ['invoice_uuid' => $invoice->uuid])->assertOk();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame('tr_mollie', $invoice->fresh()->external_id);
    }

    public function test_the_payment_carries_the_uuid_of_its_invoice(): void
    {
        $adapter = new FakeMollieHttpAdapter([
            'resource' => 'payment', 'id' => 'tr_mollie', 'status' => 'open', '_links' => ['checkout' => ['href' => 'https://www.mollie.com/checkout/x', 'type' => 'text/html']],
        ]);
        $client = new MollieApiClient($adapter);
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);
        $invoice = $this->createInvoice();

        $this->actingAs($invoice->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'mollie']))->assertRedirect('https://www.mollie.com/checkout/x');

        $this->assertSame($invoice->uuid, $adapter->bodiesSentTo('POST', '/payments')[0]['metadata']['invoice_uuid']);
    }
}
