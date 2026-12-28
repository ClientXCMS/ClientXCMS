<?php

namespace Tests\Feature\Core\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Core\Gateway\MollieType;
use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mollie\Api\MollieApiClient;
use Tests\Fixtures\Gateway\FakeMollieHttpAdapter;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class MollieSourceRemovalTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private FakeMollieHttpAdapter $mollie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createGateway(MollieType::UUID);
        $this->setEnvValue('MOLLIE_KEY', 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->mollie = new FakeMollieHttpAdapter([
            'count' => 1,
            '_embedded' => ['mandates' => [[
                'resource' => 'mandate', 'id' => 'mdt_owner', 'status' => 'valid', 'method' => 'creditcard',
                'details' => ['cardNumber' => '4242', 'cardExpiryDate' => '2030-12-31', 'consumerName' => 'Owner'],
            ]]],
            '_links' => ['self' => ['href' => 'https://api.mollie.com/v2/customers/cst_owner/mandates', 'type' => 'application/hal+json']],
        ]);
        $client = new MollieApiClient($this->mollie);
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);
    }

    private function mollieCustomer(string $mollieId): Customer
    {
        $customer = Customer::factory()->create();
        $customer->attachMetadata('mollie_customer_id', $mollieId);
        $this->mollie->customer($mollieId, $customer->id);

        return $customer;
    }

    private function revocations(): array
    {
        return collect($this->mollie->requests)->filter(fn (array $request) => $request[0] === 'DELETE')->pluck(1)->values()->all();
    }

    private function removeMandateOf(Customer $customer): void
    {
        app(MollieType::class)->removeSource(new PaymentMethodSourceDTO('mdt_owner', 'creditcard', '4242', '30', '12', $customer->id, MollieType::UUID));
    }

    public function test_a_card_removed_through_the_client_api_revokes_its_mandate(): void
    {
        $customer = $this->mollieCustomer('cst_owner');
        $token = $customer->createToken('client-api', ['*'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->deleteJson('/api/client/payment-methods/mdt_owner')
            ->assertOk();

        $this->assertSame(['https://api.mollie.com/v2/customers/cst_owner/mandates/mdt_owner'], $this->revocations());
    }

    public function test_the_mandate_is_revoked_for_the_card_owner_whoever_is_signed_in(): void
    {
        $owner = $this->mollieCustomer('cst_owner');
        $this->actingAs($this->mollieCustomer('cst_other'), 'web');

        $this->removeMandateOf($owner);

        $this->assertSame(['https://api.mollie.com/v2/customers/cst_owner/mandates/mdt_owner'], $this->revocations());
    }

    public function test_nothing_is_sent_for_an_account_without_a_mollie_customer(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($customer, 'web');

        $this->removeMandateOf($customer);

        $this->assertSame([], $this->mollie->requests);
    }
}
