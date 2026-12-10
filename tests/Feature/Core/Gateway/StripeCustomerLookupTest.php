<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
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

    private function fakeStripeCustomerCreatedFor(Customer $owner, ?int $accountId = null): void
    {
        $this->stripe = new FakeStripeHttpClient(['object' => 'list', 'data' => []], [
            '/v1/customers/search' => ['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => [
                ['id' => 'cus_owner', 'object' => 'customer', 'email' => $owner->email, 'metadata' => ['id' => (string) ($accountId ?? $owner->id)]],
            ]],
            '/v1/customers' => ['id' => 'cus_created', 'object' => 'customer', 'email' => $owner->email, 'metadata' => ['id' => (string) $owner->id]],
            '/v1/payment_methods' => ['object' => 'list', 'url' => '/v1/payment_methods', 'has_more' => false, 'data' => [
                ['id' => 'pm_owner', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_owner', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]],
            ]],
            '/v1/payment_intents' => ['id' => 'pi_lookup', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 10000, 'currency' => 'eur', 'application_fee_amount' => 0],
        ]);
        ApiRequestor::setHttpClient($this->stripe);
    }

    private function chargedCustomers(): array
    {
        return collect($this->stripe->requests)
            ->filter(fn (array $request) => parse_url($request[1], PHP_URL_PATH) === '/v1/payment_intents')
            ->map(fn (array $request) => $request[2]['customer'] ?? null)
            ->values()->all();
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

    public function test_cards_of_the_stripe_customer_created_for_this_account_are_listed(): void
    {
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomerCreatedFor($customer);

        $this->assertSame(['pm_owner'], $customer->paymentMethods()->pluck('id')->all());
    }

    public function test_cards_of_a_stripe_customer_created_for_another_account_are_not_listed(): void
    {
        $customer = Customer::factory()->unverified()->create(['email' => 'owner@example.com']);
        $this->fakeStripeCustomerCreatedFor($customer, $customer->id + 1000);

        $page = $this->actingAs($customer)->get(route('front.payment-methods.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('pm_owner', $page);
    }

    public function test_owner_pays_an_invoice_with_its_own_card(): void
    {
        $customer = Customer::factory()->create(['email' => 'owner@example.com']);
        $invoice = $this->createInvoice([], $customer);
        $this->fakeStripeCustomerCreatedFor($customer);

        $this->actingAs($customer)->post(route('front.payment-methods.pay', $invoice), ['paymentmethod' => 'pm_owner']);

        $this->assertSame(['cus_owner'], $this->chargedCustomers());
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_card_of_a_stripe_customer_created_for_another_account_does_not_pay_an_invoice(): void
    {
        $customer = Customer::factory()->unverified()->create(['email' => 'owner@example.com']);
        $invoice = $this->createInvoice([], $customer);
        $this->fakeStripeCustomerCreatedFor($customer, $customer->id + 1000);

        $this->actingAs($customer)->post(route('front.payment-methods.pay', $invoice), ['paymentmethod' => 'pm_owner']);

        $this->assertSame([], $this->chargedCustomers());
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }
}
