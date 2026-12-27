<?php

namespace Tests\Feature\Core\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Core\Gateway\MollieType;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\MollieApiClient;
use Tests\Fixtures\Gateway\FakeMollieHttpAdapter;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class MollieCustomerOwnershipTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private FakeMollieHttpAdapter $mollie;

    private Customer $owner;

    private Customer $other;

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
            'POST /customers' => fn (array $body) => ['resource' => 'customer', 'id' => 'cst_new', 'metadata' => $body['metadata']],
            'POST /payments' => fn (array $body) => [
                'resource' => 'payment', 'id' => 'tr_charge', 'status' => 'paid', 'paidAt' => now()->toIso8601String(), 'amount' => $body['amount'],
                'sequenceType' => $body['sequenceType'], '_links' => ['checkout' => ['href' => 'https://www.mollie.com/checkout/x', 'type' => 'text/html']],
            ],
        ]);
        $client = new MollieApiClient($this->mollie);
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);

        [$this->owner, $this->other] = Customer::factory()->count(2)->create()->all();
        $this->mollie->customer('cst_owner', $this->owner->id);
        $this->owner->attachMetadata('mollie_customer_id', 'cst_owner');
        $this->other->attachMetadata('mollie_customer_id', 'cst_owner');
    }

    private function pay(Customer $customer): Invoice
    {
        $invoice = $this->createInvoice([], $customer);
        app(MollieType::class)->payInvoice($invoice, new PaymentMethodSourceDTO('mdt_owner', 'creditcard', '4242', '30', '12', $customer->id, MollieType::UUID));

        return $invoice->fresh();
    }

    public function test_an_account_pays_with_its_own_mollie_customer(): void
    {
        $this->assertTrue($this->owner->paymentMethods()->contains('id', 'mdt_owner'));
        $this->assertSame(Invoice::STATUS_PAID, $this->pay($this->owner)->status);
        $this->assertSame(['cst_owner'], array_column($this->mollie->bodiesSentTo('POST', '/payments'), 'customerId'));
    }

    public function test_the_mollie_customer_of_another_account_is_neither_listed_nor_charged_nor_changed(): void
    {
        $this->assertTrue($this->other->paymentMethods()->isEmpty());
        $this->assertSame(Invoice::STATUS_PENDING, $this->pay($this->other)->status);
        app(MollieType::class)->removeSource(new PaymentMethodSourceDTO('mdt_owner', 'creditcard', '4242', '30', '12', $this->other->id, MollieType::UUID));

        $this->assertSame([['GET', 'https://api.mollie.com/v2/customers/cst_owner']], array_values(array_unique($this->mollie->requests, SORT_REGULAR)));
    }

    public function test_a_new_mollie_customer_is_created_when_the_stored_one_is_of_another_account(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->other);

        $this->assertInstanceOf(RedirectResponse::class, app(MollieType::class)->addSource($request));

        $this->assertSame(['cst_new'], array_column($this->mollie->bodiesSentTo('POST', '/payments'), 'customerId'));
        $this->assertSame('cst_new', $this->other->fresh()->getMetadata('mollie_customer_id'));
        $this->assertSame($this->other->id, $this->mollie->bodiesSentTo('POST', '/customers')[0]['metadata']['customer_id']);
    }

    public function test_a_new_mollie_customer_is_created_when_mollie_no_longer_knows_the_stored_one(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->owner);

        $this->mollie->routes['GET /customers/cst_owner'] = fn () => throw new ApiException('Unavailable', 503);
        $this->assertInstanceOf(WrongPaymentException::class, rescue(fn () => app(MollieType::class)->addSource($request), fn (\Throwable $e) => $e, false));
        $this->assertSame('cst_owner', $this->owner->fresh()->getMetadata('mollie_customer_id'));

        $this->mollie->routes['GET /customers/cst_owner'] = fn () => throw new ApiException('Gone', 410);
        $this->assertInstanceOf(RedirectResponse::class, app(MollieType::class)->addSource($request));
        $this->assertSame('cst_new', $this->owner->fresh()->getMetadata('mollie_customer_id'));
    }
}
