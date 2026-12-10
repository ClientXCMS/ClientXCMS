<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\FakeStripeHttpClient;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class StripeCustomerLookupTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createGateway('stripe');
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_lookup');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_lookup');
    }

    private function fakeStripeCustomerCreatedFor(Customer $owner): void
    {
        $this->stripe = new FakeStripeHttpClient(['object' => 'list', 'data' => []], [
            '/v1/customers/search' => ['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => [
                ['id' => 'cus_owner', 'object' => 'customer', 'email' => $owner->email, 'metadata' => ['id' => (string) $owner->id]],
            ]],
            '/v1/payment_methods' => ['object' => 'list', 'url' => '/v1/payment_methods', 'has_more' => false, 'data' => [
                ['id' => 'pm_owner', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_owner', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]],
            ]],
        ]);
        ApiRequestor::setHttpClient($this->stripe);
    }

    private function searchQueries(): array
    {
        return collect($this->stripe->requests)
            ->filter(fn (array $request) => parse_url($request[1], PHP_URL_PATH) === '/v1/customers/search')
            ->map(fn (array $request) => $request[2]['query'] ?? null)
            ->values()->all();
    }

    public function test_search_query_keeps_a_plain_email_in_one_clause(): void
    {
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomerCreatedFor($customer);

        $customer->paymentMethods();

        $this->assertSame(['email:"owner@example.com"'], $this->searchQueries());
    }

    public function test_search_query_escapes_quotes_and_backslashes_of_the_email(): void
    {
        $customer = Customer::factory()->create(['email' => 'first"last\\name" or email:"x@example.com']);
        $this->fakeStripeCustomerCreatedFor($customer);

        $customer->paymentMethods();

        $this->assertSame(['email:"first\"last\\\\name\" or email:\"x@example.com"'], $this->searchQueries());
    }
}
