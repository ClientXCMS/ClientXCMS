<?php

namespace Tests\Feature\Account;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Core\Gateway\MollieType;
use App\Core\Gateway\StripeType;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\PaymentProviderRemoval;
use App\Services\Account\AccountDeletionService;
use App\Services\Billing\PaymentProviderRemovalService;
use App\Services\Core\LocaleService;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Mollie\Api\HttpAdapter\MollieHttpAdapterInterface;
use Mollie\Api\MollieApiClient;
use Mollie\Laravel\Facades\Mollie;
use Stancer\Config as StancerConfig;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\FailingMollieHttpAdapter;
use Tests\Fixtures\Gateway\FakeMollieHttpAdapter;
use Tests\Fixtures\Gateway\FakeStripeHttpClient;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\RemovableReferenceGatewayType;
use Tests\TestCase;

class PaymentProviderRemovalRetryTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private const EMAIL = 'owner@example.com';

    private Customer $customer;

    private array $alerts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->travelTo('2027-01-10 08:00:00');
        RemovableReferenceGatewayType::$refused = [];
        RemovableReferenceGatewayType::$asked = [];
        app(PaymentTypeService::class)->add(RemovableReferenceGatewayType::UUID, RemovableReferenceGatewayType::class);
        $this->customer = Customer::factory()->create(['email' => self::EMAIL, 'firstname' => 'Ownerfirst', 'lastname' => 'Ownerlast']);
        Event::listen(MessageLogged::class, function (MessageLogged $log) {
            if ($log->level === 'critical') {
                $this->alerts[] = $log->message.json_encode($log->context);
            }
        });
    }

    private function deleteWithRefused(string ...$references): void
    {
        $this->createGateway(RemovableReferenceGatewayType::UUID);
        RemovableReferenceGatewayType::$refused = $references;
        (new AccountDeletionService)->delete($this->customer, true);
    }

    private function retryAfter(int $hours): void
    {
        $this->travel($hours)->hours();
        $this->artisan('payments:retry-removals')->assertSuccessful();
    }

    public function test_a_failed_removal_is_kept_with_its_reference_and_no_payer_detail(): void
    {
        $this->deleteWithRefused('src_b');

        $this->assertNull(Customer::find($this->customer->id));
        $removal = PaymentProviderRemoval::sole();
        $this->assertSame([RemovableReferenceGatewayType::UUID, $this->customer->id, 'src_b', 0], [$removal->gateway, $removal->customer_id, $removal->reference, $removal->attempts]);
        $this->assertSame('2027-01-10 09:00:00', $removal->next_attempt_at->toDateTimeString());
        $stored = json_encode($removal->getAttributes());
        foreach ([self::EMAIL, 'Ownerfirst', 'Ownerlast'] as $detail) {
            $this->assertStringNotContainsString($detail, $stored);
        }
    }

    public function test_nothing_is_kept_when_every_removal_succeeds(): void
    {
        $this->deleteWithRefused();

        $this->assertSame(['src_a', 'src_b'], RemovableReferenceGatewayType::$asked);
        $this->assertSame(0, PaymentProviderRemoval::count());
    }

    public function test_nothing_is_kept_when_the_account_is_not_deleted(): void
    {
        Customer::deleting(fn () => throw new \RuntimeException('The account stays.'));

        rescue(fn () => $this->deleteWithRefused('src_b'), null, false);

        $this->assertNotNull(Customer::find($this->customer->id));
        $this->assertSame(0, PaymentProviderRemoval::count());
    }

    public function test_a_retry_removes_what_was_left_and_only_once(): void
    {
        $this->deleteWithRefused('src_b');
        RemovableReferenceGatewayType::$refused = [];
        RemovableReferenceGatewayType::$asked = [];

        $this->artisan('payments:retry-removals')->assertSuccessful();
        $this->assertSame([], RemovableReferenceGatewayType::$asked, 'nothing is due yet');

        $this->retryAfter(1);
        $this->retryAfter(200);

        $this->assertSame(['src_b'], RemovableReferenceGatewayType::$asked);
        $this->assertSame(0, PaymentProviderRemoval::count());
        $this->assertSame([], $this->alerts);
    }

    public function test_a_removal_taken_by_another_run_is_left_to_it(): void
    {
        $this->deleteWithRefused('src_b');
        RemovableReferenceGatewayType::$asked = [];
        $this->travel(2)->hours();
        $stale = PaymentProviderRemoval::sole();
        PaymentProviderRemoval::whereKey($stale->id)->update(['attempts' => 1]);

        app(PaymentProviderRemovalService::class)->retry($stale);

        $this->assertSame([], RemovableReferenceGatewayType::$asked);
    }

    public function test_the_retries_are_bounded_then_the_operator_is_alerted_once(): void
    {
        $this->deleteWithRefused('src_b');
        RemovableReferenceGatewayType::$asked = [];

        foreach ([1, 6, 24, 72] as $hours) {
            $this->retryAfter($hours);
        }
        $this->assertCount(4, RemovableReferenceGatewayType::$asked);
        $this->assertSame([], $this->alerts);

        $this->retryAfter(168);
        $this->assertCount(1, $this->alerts);
        $this->retryAfter(1000);

        $this->assertCount(5, RemovableReferenceGatewayType::$asked);
        $this->assertNotNull(PaymentProviderRemoval::sole()->abandoned_at);
        $this->assertCount(1, $this->alerts);
        $this->assertStringContainsString('src_b', $this->alerts[0]);
        $this->assertStringNotContainsString(self::EMAIL, $this->alerts[0]);
    }

    public function test_a_retry_that_never_came_back_still_counts(): void
    {
        $this->deleteWithRefused('src_b');
        RemovableReferenceGatewayType::$asked = [];
        PaymentProviderRemoval::query()->update(['attempts' => 5, 'next_attempt_at' => now()]);

        $this->retryAfter(1);

        $this->assertSame([], RemovableReferenceGatewayType::$asked);
        $this->assertNotNull(PaymentProviderRemoval::sole()->abandoned_at);
        $this->assertCount(1, $this->alerts);
    }

    public function test_the_operator_can_start_again_or_close_an_abandoned_removal(): void
    {
        $this->deleteWithRefused('src_a', 'src_b');
        PaymentProviderRemoval::query()->update(['attempts' => 5, 'abandoned_at' => now(), 'next_attempt_at' => null]);
        [$first, $second] = PaymentProviderRemoval::orderBy('id')->get();
        RemovableReferenceGatewayType::$refused = [];
        RemovableReferenceGatewayType::$asked = [];

        $this->artisan('payments:retry-removals', ['--done' => [$first->id]])->assertSuccessful();
        $this->assertSame([$second->id], PaymentProviderRemoval::pluck('id')->all());
        $this->assertSame([], RemovableReferenceGatewayType::$asked);

        $this->artisan('payments:retry-removals', ['--abandoned' => true])->assertSuccessful();
        $this->assertSame([$second->reference], RemovableReferenceGatewayType::$asked);
        $this->assertSame(0, PaymentProviderRemoval::count());
    }

    public function test_the_dashboard_shows_an_abandoned_removal_to_the_staff_who_read_the_logs(): void
    {
        $this->deleteWithRefused('src_b');
        $message = fn () => __('admin.dashboard.provider_removals_abandoned', ['count' => 1, 'items' => '#'.PaymentProviderRemoval::sole()->id.' (removable-reference, src_b)']);
        $this->performAdminAction('GET', route('admin.dashboard'))->assertOk()->assertDontSee($message());

        PaymentProviderRemoval::query()->update(['abandoned_at' => now()]);

        $this->performAdminAction('GET', route('admin.dashboard'))->assertOk()->assertSee($message());
        $this->performAdminAction('GET', route('admin.dashboard'), [], ['admin.show_customers'])->assertOk()->assertDontSee($message());
    }

    public function test_the_retry_is_scheduled_every_hour_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'payments:retry-removals'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_the_table_is_created_once_and_dropped_by_its_migration(): void
    {
        $migration = require database_path('migrations/2026_12_24_000002_create_payment_provider_removals_table.php');
        $this->deleteWithRefused('src_b');

        $migration->up();
        $this->assertSame(1, PaymentProviderRemoval::count());

        // Pretended: a real drop would commit the transaction of the test.
        $queries = DB::pretend(fn () => $migration->down());
        $this->assertSame(['drop table if exists `payment_provider_removals`'], array_column($queries, 'query'));
    }

    private function stripe(array $body, array $byPath = [], int $status = 200, array $statusByPath = []): FakeStripeHttpClient
    {
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_removal');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_removal');
        $client = new FakeStripeHttpClient($body, $byPath, $status, $statusByPath);
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    private function stripeCustomer(int $accountId): array
    {
        return ['id' => 'cus_owner', 'object' => 'customer', 'email' => self::EMAIL, 'metadata' => ['id' => (string) $accountId]];
    }

    private function deletions(array $requests): array
    {
        return collect($requests)->filter(fn (array $request) => strtoupper($request[0]) === 'DELETE')->map(fn (array $request) => parse_url($request[1], PHP_URL_PATH))->values()->all();
    }

    public function test_a_stripe_customer_is_removed_by_a_retry(): void
    {
        $this->createGateway('stripe');
        $this->customer->attachMetadata('stripe_customer_id', 'cus_owner');
        $this->stripe(['error' => ['type' => 'api_error', 'message' => 'Try again later']], [], 500);
        (new AccountDeletionService)->delete($this->customer, true);
        $this->assertSame('cus_owner', PaymentProviderRemoval::sole()->reference);
        $stripe = $this->stripe([], ['/v1/customers/cus_owner' => $this->stripeCustomer($this->customer->id)]);

        $this->retryAfter(1);

        $this->assertSame(['/v1/customers/cus_owner'], $this->deletions($stripe->requests));
        $this->assertSame(0, PaymentProviderRemoval::count());
    }

    public function test_a_stripe_customer_already_removed_or_of_another_account_is_left_alone(): void
    {
        $this->createGateway('stripe');
        foreach ([['id' => 'cus_owner', 'object' => 'customer', 'deleted' => true], $this->stripeCustomer(999999)] as $found) {
            $stripe = $this->stripe([], ['/v1/customers/cus_owner' => $found]);
            app(StripeType::class)->forgetReference('cus_owner', $this->customer->id);
            $this->assertSame([], $this->deletions($stripe->requests));
        }
        $stripe = $this->stripe(['error' => ['type' => 'invalid_request_error', 'message' => 'No such customer']], [], 404);
        app(StripeType::class)->forgetReference('cus_owner', $this->customer->id);
        $this->assertSame([], $this->deletions($stripe->requests));
    }

    public function test_an_unknown_stripe_customer_is_left_to_the_operator(): void
    {
        $this->createGateway('stripe');
        $this->stripe(['error' => ['type' => 'api_error', 'message' => 'No such customer: '.self::EMAIL]], [], 500);

        (new AccountDeletionService)->delete($this->customer, true);

        $removal = PaymentProviderRemoval::sole();
        $this->assertNull($removal->reference);
        $this->assertNotNull($removal->abandoned_at);
        $this->assertCount(1, $this->alerts);
        $this->assertStringNotContainsString(self::EMAIL, $this->alerts[0]);
    }

    private function mollie(MollieHttpAdapterInterface $adapter): void
    {
        $this->setEnvValue('MOLLIE_KEY', 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $client = new MollieApiClient($adapter);
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);
        Mollie::clearResolvedInstances();
    }

    public function test_a_mollie_customer_is_removed_by_a_retry(): void
    {
        $this->createGateway('mollie');
        $this->customer->attachMetadata('mollie_customer_id', 'cst_owner');
        $this->mollie(new FailingMollieHttpAdapter('Unavailable for '.self::EMAIL, 503));
        (new AccountDeletionService)->delete($this->customer, true);
        $this->assertSame('cst_owner', PaymentProviderRemoval::sole()->reference);
        $adapter = new FakeMollieHttpAdapter(['resource' => 'customer', 'id' => 'cst_owner', 'metadata' => ['customer_id' => $this->customer->id]]);
        $this->mollie($adapter);

        $this->retryAfter(1);

        $this->assertSame(['/v2/customers/cst_owner'], $this->deletions($adapter->requests));
        $this->assertSame(0, PaymentProviderRemoval::count());
    }

    public function test_a_mollie_customer_already_removed_is_not_an_error(): void
    {
        foreach ([404, 410] as $status) {
            $this->mollie(new FailingMollieHttpAdapter('Gone', $status));
            app(MollieType::class)->forgetReference('cst_owner', $this->customer->id);
        }
        $this->expectExceptionCode(503);
        $this->mollie(new FailingMollieHttpAdapter('Unavailable', 503));
        app(MollieType::class)->forgetReference('cst_owner', $this->customer->id);
    }

    public function test_a_stancer_customer_is_removed_by_a_retry(): void
    {
        $this->createGateway('stancer');
        $this->customer->attachMetadata('test_stancer_id', 'cust_owner');
        $this->setEnvValue('STANCER_SECRET_KEY', 'stest_deletiondeletiondeletion');
        $this->setEnvValue('STANCER_PUBLIC_KEY', 'ptest_deletiondeletiondeletion');
        $json = ['Content-Type' => 'application/json'];
        $found = json_encode(['id' => 'cust_owner', 'email' => self::EMAIL, 'external_id' => (string) $this->customer->id, 'created' => 1700000000, 'livemode' => false]);
        $calls = [];
        $stack = HandlerStack::create(new MockHandler([new Response(500, $json, '{}'), new Response(200, $json, $found), new Response(204)]));
        $stack->push(Middleware::history($calls));
        $http = new GuzzleClient(['handler' => $stack]);
        $this->app->bind(StancerConfig::class, fn ($app, array $params) => (new StancerConfig($params['keys']))->setHttpClient($http));
        (new AccountDeletionService)->delete($this->customer, true);
        $this->assertSame('cust_owner', PaymentProviderRemoval::sole()->reference);

        $this->retryAfter(1);

        $this->assertSame(['GET', 'GET', 'DELETE'], array_map(fn (array $call) => $call['request']->getMethod(), $calls));
        $this->assertSame(0, PaymentProviderRemoval::count());
    }

    public function test_a_gateway_whose_type_is_no_longer_loaded_is_not_reported_as_removed(): void
    {
        $this->deleteWithRefused('src_b');
        PaymentProviderRemoval::query()->update(['gateway' => 'removed-extension']);

        $this->retryAfter(1);

        $this->assertSame(1, PaymentProviderRemoval::sole()->attempts);
    }

    public function test_a_gateway_whose_type_is_not_loaded_gives_nothing_to_retry(): void
    {
        $this->createGateway('removed-extension', 'hidden');

        (new AccountDeletionService)->delete($this->customer, true);

        $this->assertNull(Customer::find($this->customer->id));
        $this->assertSame(0, PaymentProviderRemoval::count());
        $this->assertSame([], $this->alerts);
    }

    public function test_a_payment_method_that_stays_at_the_provider_is_not_shown_as_deleted(): void
    {
        $this->createGateway(RemovableReferenceGatewayType::UUID);
        GatewayService::forgotAvailable();
        RemovableReferenceGatewayType::$refused = ['src_a'];

        $this->actingAs($this->customer)->delete(route('front.payment-methods.delete', ['paymentMethod' => 'src_a']))
            ->assertRedirect()->assertSessionHas('error', __('client.payment-methods.errors.generic'))->assertSessionMissing('success');
    }

    public function test_the_gateways_report_a_payment_method_they_could_not_add_or_remove(): void
    {
        $this->createGateway('stripe');
        $this->createGateway('mollie');
        $this->customer->attachMetadata('mollie_customer_id', 'cst_owner');
        $this->mollie(new FailingMollieHttpAdapter('Refused', 422));
        $this->stripe(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Refused']], [], 402);
        foreach (['stripe' => StripeType::class, 'mollie' => MollieType::class] as $uuid => $type) {
            $this->actingAs($this->customer)->post(route('front.payment-methods.add', ['gateway' => Gateway::firstWhere('uuid', $uuid)]), ['stripe_token' => 'tok_1'])
                ->assertSessionHas('error', __('client.payment-methods.errors.generic'))->assertSessionMissing('success');
            $failure = null;
            try {
                app($type)->removeSource(new PaymentMethodSourceDTO('src_1', 'visa', '4242', '12', '2030', $this->customer->id, $uuid));
            } catch (\Exception $e) {
                $failure = $e;
            }
            $this->assertInstanceOf(WrongPaymentException::class, $failure, $uuid);
        }
    }
}
