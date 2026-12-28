<?php

namespace Tests\Feature\Core\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Core\Gateway\MollieType;
use App\Core\Gateway\StripeType;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Core\LocaleService;
use App\Services\Store\GatewayService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Mollie\Api\MollieApiClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Stancer\Config as StancerConfig;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\FailingMollieHttpAdapter;
use Tests\Fixtures\Gateway\FakeStripeHttpClient;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class GatewayErrorLogTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private const PAYER = 'payer@example.com';

    private const MESSAGE = 'The card of '.self::PAYER.' was refused';

    private array $logs = [];

    private Customer $customer;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->customer = Customer::factory()->create();
        $this->customer->attachMetadata('mollie_customer_id', 'cst_owner');
        $this->invoice = $this->createInvoice(['external_id' => 'ext_1'], $this->customer);
        Event::listen(MessageLogged::class, function (MessageLogged $log) {
            $exception = $log->context['exception'] ?? null;
            $this->logs[] = $log->message.' '.json_encode($log->context).($exception instanceof \Throwable ? ' '.$exception : '');
        });
    }

    private function failStripe(string $code = 'card_declined', array $accepted = []): void
    {
        $this->createGateway(StripeType::UUID);
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_log');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_log');
        ApiRequestor::setHttpClient(new FakeStripeHttpClient(['error' => ['type' => 'card_error', 'code' => $code, 'message' => self::MESSAGE]], $accepted, 402, array_fill_keys(array_keys($accepted), 200)));
    }

    private function failMollie(): void
    {
        $this->createGateway(MollieType::UUID);
        $this->setEnvValue('MOLLIE_KEY', 'test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $client = new MollieApiClient(new FailingMollieHttpAdapter(self::MESSAGE, 422));
        $client->setApiKey('test_dHar4XY7LxsDOtmnkVtjNVWXLSlXsM');
        $this->app->instance(MollieApiClient::class, $client);
    }

    private function failStancer(): void
    {
        $this->createGateway('stancer');
        $this->setEnvValue('STANCER_SECRET_KEY', 'stest_deletiondeletiondeletion');
        $this->setEnvValue('STANCER_PUBLIC_KEY', 'ptest_deletiondeletiondeletion');
        $body = json_encode(['error' => ['message' => self::MESSAGE]]);
        $http = new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([new Response(400, ['Content-Type' => 'application/json'], $body)]))]);
        $this->app->bind(StancerConfig::class, fn ($app, array $params) => (new StancerConfig($params['keys']))->setHttpClient($http));
    }

    private function pay(string $gateway): void
    {
        GatewayService::forgotAvailable();
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $this->invoice, 'gateway' => $gateway]))
            ->assertSessionHas('error', __('store.checkout.wrong_payment'));
    }

    private function source(string $gateway): PaymentMethodSourceDTO
    {
        return new PaymentMethodSourceDTO('src_1', 'visa', '4242', '12', '2030', $this->customer->id, $gateway);
    }

    private function assertLogged(string $gateway, string $operation, string $error, string|int $code): void
    {
        $logs = implode("\n", $this->logs);
        $this->assertStringNotContainsString(self::PAYER, $logs);
        $entry = collect($this->logs)->first(fn (string $log) => str_contains($log, $operation) && str_contains($log, $error));
        $this->assertNotNull($entry, $logs);
        $this->assertStringContainsString($gateway, $entry);
        $this->assertStringContainsString((string) $code, $entry);
    }

    public function test_a_stripe_payment_that_cannot_start(): void
    {
        $this->failStripe(accepted: [
            '/v1/customers/search' => ['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => []],
            '/v1/customers' => ['id' => 'cus_log', 'object' => 'customer', 'metadata' => []],
        ]);
        InvoiceItem::factory()->create(['invoice_id' => $this->invoice->id, 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => 120, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 20]);
        $this->invoice->update(['tax' => 20, 'total' => 120]);

        $this->pay('stripe');

        $this->assertLogged('stripe', 'createPayment', 'CardException', 'card_declined');
        $this->assertLogged('stripe', 'getStripeRate', 'CardException', 'card_declined');
    }

    public function test_a_card_that_stripe_does_not_add(): void
    {
        $this->failStripe();

        $this->actingAs($this->customer)->post(route('front.payment-methods.add', ['gateway' => Gateway::firstWhere('uuid', 'stripe')]), ['stripe_token' => 'tok_1']);

        $this->assertLogged('stripe', 'addSource', 'CardException', 'card_declined');
    }

    public function test_a_card_that_stripe_does_not_remove(): void
    {
        $this->failStripe();

        rescue(fn () => app(StripeType::class)->removeSource($this->source('stripe')));

        $this->assertLogged('stripe', 'removeSource', 'CardException', 'card_declined');
    }

    public static function savedMethodGateways(): array
    {
        return ['stripe' => ['stripe', 'CardException', 'card_declined'], 'mollie' => ['mollie', 'ApiException', '422']];
    }

    #[DataProvider('savedMethodGateways')]
    public function test_a_saved_payment_method_that_is_refused(string $gateway, string $error, string $code): void
    {
        $gateway === 'stripe' ? $this->failStripe() : $this->failMollie();

        $result = $this->customer->payInvoiceWithPaymentMethod($this->invoice, $this->source($gateway));

        $this->assertFalse($result->success);
        $this->assertStringNotContainsString(self::PAYER, $result->message);
        $this->assertStringContainsString($code, $result->message);
        $this->assertLogged($gateway, 'payInvoice', $error, $code);
    }

    public function test_a_mollie_payment_that_cannot_start(): void
    {
        $this->failMollie();

        $this->pay('mollie');

        $this->assertLogged('mollie', 'createPayment', 'ApiException', 422);
    }

    public function test_a_mollie_notification_that_cannot_be_checked(): void
    {
        $this->failMollie();

        $this->postJson('/gateways/mollie/notification', ['id' => 'tr_1'])->assertNotFound();

        $this->assertLogged('mollie', 'notification', 'ApiException', 422);
    }

    public function test_mollie_payment_methods_that_cannot_be_managed(): void
    {
        $this->failMollie();
        $mollie = app(MollieType::class);

        $this->assertSame([], $mollie->getSources($this->customer));
        rescue(fn () => $mollie->removeSource($this->source('mollie')));
        $this->actingAs($this->customer)->post(route('front.payment-methods.add', ['gateway' => Gateway::firstWhere('uuid', 'mollie')]));

        $this->assertLogged('mollie', 'getSources', 'ApiException', 422);
        $this->assertLogged('mollie', 'removeSource', 'ApiException', 422);
        $this->assertLogged('mollie', 'addSource', 'ApiException', 422);
    }

    public static function hostedGateways(): array
    {
        return [
            'sumup' => ['sumup', ['SUMUP_API_KEY' => 'key', 'SUMUP_MERCHANT_CODE' => 'merchant'], 'api.sumup.com/*', ['error_message' => self::MESSAGE]],
            'square' => ['square', ['SQUARE_ACCESS_TOKEN' => 'token', 'SQUARE_LOCATION_ID' => 'location'], '*squareup*', ['errors' => [['detail' => self::MESSAGE]]]],
        ];
    }

    #[DataProvider('hostedGateways')]
    public function test_a_hosted_payment_that_fails(string $gateway, array $env, string $host, array $refusal): void
    {
        $this->createGateway($gateway);
        foreach ($env as $key => $value) {
            $this->setEnvValue($key, $value);
        }
        Http::fake([$host => Http::sequence()->push($refusal, 422)->pushFailedConnection(self::MESSAGE)]);

        $this->pay($gateway);
        $this->invoice->update(['paymethod' => $gateway, 'external_id' => 'ext_1']);
        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $this->invoice, 'gateway' => $gateway]));

        $this->assertLogged($gateway, 'createPayment', 'WrongPaymentException', 422);
        $this->assertLogged($gateway, 'processPayment', 'ConnectionException', 0);
    }

    public function test_a_stancer_payment_that_cannot_start(): void
    {
        $this->failStancer();

        $this->pay('stancer');

        $this->assertLogged('stancer', 'createPayment', 'BadRequestException', 400);
    }
}
