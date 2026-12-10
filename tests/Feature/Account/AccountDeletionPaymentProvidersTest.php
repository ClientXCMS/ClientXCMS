<?php

namespace Tests\Feature\Account;

use App\Models\Account\Customer;
use App\Services\Account\AccountDeletionService;
use App\Services\Core\PaymentTypeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Mollie\Api\MollieApiClient;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\FakeMollieHttpAdapter;
use Tests\Fixtures\Gateway\FakeStripeHttpClient;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\RecordingSourcesGatewayType;
use Tests\Fixtures\Gateway\UnloadableGatewayType;
use Tests\TestCase;

class AccountDeletionPaymentProvidersTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private ?FakeStripeHttpClient $stripe = null;

    private function configureStripe(): void
    {
        $this->createGateway('stripe');
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_deletion');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_deletion');
    }

    private function fakeStripeCustomers(Customer $owner, int $status = 200): void
    {
        $body = $status === 200
            ? ['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => [
                ['id' => 'cus_owner', 'object' => 'customer', 'email' => $owner->email, 'metadata' => ['id' => (string) $owner->id]],
                ['id' => 'cus_other', 'object' => 'customer', 'email' => $owner->email, 'metadata' => ['id' => (string) ($owner->id + 1000)]],
            ]]
            : ['error' => ['type' => 'api_error', 'message' => 'No such customer: '.$owner->email]];
        $this->stripe = new FakeStripeHttpClient($body, $status === 200 ? [
            '/v1/customers/cus_owner' => ['id' => 'cus_owner', 'object' => 'customer', 'deleted' => true],
            '/v1/payment_methods' => ['object' => 'list', 'url' => '/v1/payment_methods', 'has_more' => false, 'data' => []],
        ] : [], $status);
        ApiRequestor::setHttpClient($this->stripe);
    }

    private function stripeRequests(string $method): array
    {
        return collect($this->stripe?->requests ?? [])
            ->filter(fn (array $request) => strtolower($request[0]) === $method)
            ->map(fn (array $request) => parse_url($request[1], PHP_URL_PATH))
            ->values()->all();
    }

    private function recordWarnings(): \ArrayObject
    {
        $warnings = new \ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $log) use ($warnings) {
            if ($log->level === 'warning') {
                $warnings[] = $log;
            }
        });

        return $warnings;
    }

    private function deleteQuietly(Customer $customer): void
    {
        rescue(fn () => (new AccountDeletionService)->delete($customer, true), null, false);
    }

    public function test_the_stripe_customer_created_for_the_account_is_deleted(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomers($customer);

        $this->deleteQuietly($customer);

        $this->assertSame(['/v1/customers/cus_owner'], $this->stripeRequests('delete'));
        $this->assertNull(Customer::find($customer->id));
    }

    public function test_the_stripe_customer_is_deleted_when_staff_delete_the_account(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomers($customer);

        $this->performAdminAction('DELETE', route('admin.customers.destroy', $customer), ['force' => true]);

        $this->assertSame(['/v1/customers/cus_owner'], $this->stripeRequests('delete'));
        $this->assertNull(Customer::find($customer->id));
    }

    public function test_providers_the_account_never_used_are_left_alone(): void
    {
        $this->createGateway('stripe');
        $this->createGateway('mollie', 'hidden');
        $this->setEnvValue('STRIPE_PRIVATE_KEY', '');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', '');
        $this->setEnvValue('MOLLIE_KEY', '');
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomers($customer);
        $warnings = $this->recordWarnings();

        $this->deleteQuietly($customer);

        $this->assertSame([], $this->stripe->requests);
        $this->assertCount(0, $warnings);
        $this->assertNull(Customer::find($customer->id));
    }

    public function test_the_account_is_deleted_when_stripe_is_unavailable(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomers($customer, 500);
        $warnings = $this->recordWarnings();

        $this->deleteQuietly($customer);

        $this->assertNull(Customer::find($customer->id));
        $this->assertCount(1, $warnings);
        $this->assertSame('stripe', $warnings[0]->context['gateway'] ?? null);
        $this->assertSame($customer->id, $warnings[0]->context['customer_id'] ?? null);
        $this->assertStringNotContainsString('owner@example.com', $warnings[0]->message.json_encode($warnings[0]->context));
    }

    private function fakeMollieCustomer(int $accountId): FakeMollieHttpAdapter
    {
        $this->createGateway('mollie', 'hidden');
        $this->setEnvValue('MOLLIE_KEY', 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $adapter = new FakeMollieHttpAdapter(['resource' => 'customer', 'id' => 'cst_owner', 'metadata' => ['customer_id' => $accountId]]);
        $client = new MollieApiClient($adapter);
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);

        return $adapter;
    }

    private function mollieDeletions(FakeMollieHttpAdapter $adapter): array
    {
        return collect($adapter->requests)->filter(fn (array $request) => $request[0] === 'DELETE')->pluck(1)->values()->all();
    }

    public function test_the_mollie_customer_of_the_account_is_deleted(): void
    {
        $customer = Customer::factory()->create();
        $adapter = $this->fakeMollieCustomer($customer->id);
        $customer->attachMetadata('mollie_customer_id', 'cst_owner');

        $this->deleteQuietly($customer);

        $this->assertSame(['https://api.mollie.com/v2/customers/cst_owner'], $this->mollieDeletions($adapter));
    }

    public function test_a_mollie_customer_created_for_another_account_is_kept(): void
    {
        $customer = Customer::factory()->create();
        $adapter = $this->fakeMollieCustomer($customer->id + 1000);
        $customer->attachMetadata('mollie_customer_id', 'cst_owner');

        $this->deleteQuietly($customer);

        $this->assertSame([], $this->mollieDeletions($adapter));
    }

    public function test_the_stripe_customer_is_remembered_once_used(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomers($customer);

        $customer->paymentMethods();

        $this->assertSame('cus_owner', $customer->fresh()->getMetadata('stripe_customer_id'));
    }

    public function test_the_stripe_customer_is_deleted_after_the_email_changed(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'new@example.com']);
        $customer->attachMetadata('stripe_customer_id', 'cus_owner');
        $this->fakeStoredStripeCustomer($customer->id);

        $this->deleteQuietly($customer);

        $this->assertSame(['/v1/customers/cus_owner'], $this->stripeRequests('delete'));
    }

    public function test_a_stored_stripe_customer_of_another_account_is_kept(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'new@example.com']);
        $customer->attachMetadata('stripe_customer_id', 'cus_owner');
        $this->fakeStoredStripeCustomer($customer->id + 1000);

        $this->deleteQuietly($customer);

        $this->assertSame([], $this->stripeRequests('delete'));
    }

    public function test_the_stripe_customer_is_deleted_when_the_remembered_one_no_longer_exists(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $customer->attachMetadata('stripe_customer_id', 'cus_gone');
        $this->stripe = new FakeStripeHttpClient(['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => [
            ['id' => 'cus_owner', 'object' => 'customer', 'email' => $customer->email, 'metadata' => ['id' => (string) $customer->id]],
        ]], [
            '/v1/customers/cus_owner' => ['id' => 'cus_owner', 'object' => 'customer', 'deleted' => true],
            '/v1/customers/cus_gone' => ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such customer']],
        ], 200, ['/v1/customers/cus_gone' => 404]);
        ApiRequestor::setHttpClient($this->stripe);
        $warnings = $this->recordWarnings();

        $this->deleteQuietly($customer);

        $this->assertSame(['/v1/customers/cus_owner'], $this->stripeRequests('delete'));
        $this->assertCount(0, $warnings);
    }

    private function fakeRememberedLookupFailure(Customer $customer, int $status): void
    {
        $customer->attachMetadata('stripe_customer_id', 'cus_remembered');
        $this->stripe = new FakeStripeHttpClient(['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => [
            ['id' => 'cus_owner', 'object' => 'customer', 'email' => $customer->email, 'metadata' => ['id' => (string) $customer->id]],
        ]], [
            '/v1/customers/cus_owner' => ['id' => 'cus_owner', 'object' => 'customer', 'deleted' => true],
            '/v1/customers/cus_remembered' => ['error' => ['type' => 'api_error', 'message' => 'Try again later']],
        ], 200, ['/v1/customers/cus_remembered' => $status]);
        ApiRequestor::setHttpClient($this->stripe);
    }

    public function test_a_failed_lookup_of_the_remembered_stripe_customer_is_logged(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeRememberedLookupFailure($customer, 429);
        $warnings = $this->recordWarnings();

        $this->deleteQuietly($customer);

        $this->assertSame(['/v1/customers/cus_owner'], $this->stripeRequests('delete'));
        $this->assertCount(1, $warnings);
    }

    public function test_the_stripe_customer_found_by_email_is_deleted_when_the_remembered_lookup_fails(): void
    {
        $this->configureStripe();
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeRememberedLookupFailure($customer, 500);

        $this->deleteQuietly($customer);

        $this->assertSame(['/v1/customers/cus_owner'], $this->stripeRequests('delete'));
    }

    private function fakeStoredStripeCustomer(int $accountId): void
    {
        $this->stripe = new FakeStripeHttpClient(['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => []], [
            '/v1/customers/cus_owner' => ['id' => 'cus_owner', 'object' => 'customer', 'email' => 'old@example.com', 'metadata' => ['id' => (string) $accountId]],
        ]);
        ApiRequestor::setHttpClient($this->stripe);
    }

    public function test_the_saved_sources_of_other_gateways_are_removed(): void
    {
        app(PaymentTypeService::class)->add(RecordingSourcesGatewayType::UUID, RecordingSourcesGatewayType::class);
        $this->createGateway(RecordingSourcesGatewayType::UUID, 'hidden');
        RecordingSourcesGatewayType::$removed = [];
        $customer = Customer::factory()->create();

        $this->deleteQuietly($customer);

        $this->assertSame(['src_'.$customer->id], RecordingSourcesGatewayType::$removed);
    }

    public function test_the_account_is_deleted_when_a_gateway_cannot_be_loaded(): void
    {
        app(PaymentTypeService::class)->add(UnloadableGatewayType::UUID, UnloadableGatewayType::class);
        $this->createGateway(UnloadableGatewayType::UUID, 'hidden');
        $customer = Customer::factory()->create();

        $this->deleteQuietly($customer);

        $this->assertNull(Customer::find($customer->id));
    }
}
