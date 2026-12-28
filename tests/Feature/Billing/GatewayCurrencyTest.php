<?php

namespace Tests\Feature\Billing;

use App\Mail\Invoice\SubscriptionFailedEmail;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\BasketRow;
use App\Services\Core\LocaleService;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Gateway\CurrencyBoundGatewayType;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class GatewayCurrencyTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->withoutVite();
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['store_currency' => 'EUR']);
        CurrencyBoundGatewayType::$payments = [];
        app(PaymentTypeService::class)->add(CurrencyBoundGatewayType::UUID, CurrencyBoundGatewayType::class);
        $this->createGateway(CurrencyBoundGatewayType::UUID);
        GatewayService::forgotAvailable();
    }

    public static function currencies(): array
    {
        return ['accepted currency' => ['USD', true], 'refused currency' => ['GBP', false]];
    }

    #[DataProvider('currencies')]
    public function test_only_the_gateways_that_accept_the_currency_are_available(string $currency, bool $accepted): void
    {
        $uuids = GatewayService::getAvailableFor($currency)->pluck('uuid');

        $this->assertSame($accepted, $uuids->contains(CurrencyBoundGatewayType::UUID));
        $this->assertContains('stripe', $uuids);
    }

    public function test_a_payment_without_currency_leaves_out_a_gateway_bound_to_one(): void
    {
        $this->assertNotContains(CurrencyBoundGatewayType::UUID, GatewayService::getAvailableFor(null)->pluck('uuid'));
    }

    #[DataProvider('currencies')]
    public function test_an_invoice_is_paid_with_a_gateway_that_accepts_its_currency(string $currency, bool $accepted): void
    {
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceIn($currency, $customer);

        $response = $this->actingAs($customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => CurrencyBoundGatewayType::UUID]));

        $this->assertPaid($accepted, $currency);
        if (! $accepted) {
            $response->assertRedirect(route('front.invoices.show', $invoice))->assertSessionHas('error', __('store.checkout.gateway_not_found'));
            $this->assertNotSame(CurrencyBoundGatewayType::UUID, $invoice->fresh()->paymethod);
        }
    }

    #[DataProvider('currencies')]
    public function test_the_api_pays_an_invoice_with_a_gateway_that_accepts_its_currency(string $currency, bool $accepted): void
    {
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceIn($currency, $customer);
        $token = $customer->createToken('client-api', ['client-api'])->plainTextToken;

        $this->withToken($token)->postJson('/api/client/invoices/'.$invoice->uuid.'/pay/'.CurrencyBoundGatewayType::UUID)
            ->assertStatus($accepted ? 200 : 400);

        $this->assertPaid($accepted, $currency);
    }

    #[DataProvider('currencies')]
    public function test_a_saved_payment_method_pays_an_invoice_in_an_accepted_currency(string $currency, bool $accepted): void
    {
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceIn($currency, $customer);

        $this->actingAs($customer)->post(route('front.payment-methods.pay', ['invoice' => $invoice]), ['paymentmethod' => 'bound_'.$customer->id])
            ->assertSessionHas($accepted ? 'success' : 'error');

        $this->assertPaid($accepted, $currency);
    }

    #[DataProvider('currencies')]
    public function test_the_invoice_page_offers_the_saved_payment_methods_that_accept_its_currency(string $currency, bool $accepted): void
    {
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceIn($currency, $customer);

        $response = $this->actingAs($customer)->get(route('front.invoices.show', ['invoice' => $invoice]))->assertOk();
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        $this->assertSame($accepted, str_contains($response->getContent(), 'value="bound_'.$customer->id.'"'));
    }

    #[DataProvider('currencies')]
    public function test_the_admin_invoice_page_offers_what_accepts_its_currency(string $currency, bool $accepted): void
    {
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceIn($currency, $customer);

        $response = $this->performAdminAction('GET', route('admin.invoices.show', ['invoice' => $invoice]))->assertOk();

        $this->assertSame($accepted, array_key_exists(CurrencyBoundGatewayType::UUID, $response->viewData('gateways')));
        $this->assertArrayHasKey('stripe', $response->viewData('gateways'));
        $this->assertSame($accepted, str_contains($response->getContent(), 'value="bound_'.$customer->id.'"'));
    }

    public function test_the_admin_invoice_page_keeps_the_gateway_already_recorded(): void
    {
        $invoice = $this->invoiceIn('GBP', Customer::factory()->create());
        $invoice->update(['paymethod' => CurrencyBoundGatewayType::UUID]);

        $response = $this->performAdminAction('GET', route('admin.invoices.show', ['invoice' => $invoice]))->assertOk();

        $this->assertArrayHasKey(CurrencyBoundGatewayType::UUID, $response->viewData('gateways'));
    }

    #[DataProvider('currencies')]
    public function test_a_basket_is_paid_with_a_gateway_that_accepts_its_currency(string $currency, bool $accepted): void
    {
        $customer = Customer::factory()->create();
        $product = $this->createProductModel(prices: []);
        $this->createPriceModel($product->id, $currency);
        $basket = $this->createBasketForCustomer($customer);
        BasketRow::create(['basket_id' => $basket->id, 'product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => $currency]);

        $response = $this->actingAs($customer)->post(route('front.store.basket.checkout'), [
            'gateway' => CurrencyBoundGatewayType::UUID,
        ] + $customer->only(['firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'country', 'region', 'phone', 'email']));

        $response->assertSessionHasNoErrors();
        $this->assertPaid($accepted, $currency);
        $this->assertSame($accepted ? 1 : 0, Invoice::count());
        if (! $accepted) {
            $response->assertSessionHas('error', __('store.checkout.gateway_not_found'));
        }
    }

    #[DataProvider('currencies')]
    public function test_a_service_is_renewed_with_a_gateway_that_accepts_its_currency(string $currency, bool $accepted): void
    {
        $service = $this->serviceIn($currency);

        $this->actingAs($service->customer)->get(route('front.services.renew', ['service' => $service, 'gateway' => CurrencyBoundGatewayType::UUID]));

        $this->assertPaid($accepted, $currency);
        $this->assertSame($accepted ? 1 : 0, Invoice::count());
    }

    #[DataProvider('currencies')]
    public function test_a_billing_change_is_paid_with_a_gateway_that_accepts_the_currency(string $currency, bool $accepted): void
    {
        $service = $this->serviceIn($currency);

        $response = $this->actingAs($service->customer)->post(route('front.services.billing', ['service' => $service]), [
            'billing' => 'monthly', 'gateway' => CurrencyBoundGatewayType::UUID, 'pay' => '1',
        ]);

        $this->assertPaid($accepted, $currency);
        if (! $accepted) {
            $response->assertSessionHasErrors('gateway');
        }
    }

    public function test_a_free_service_is_renewed_whatever_its_currency(): void
    {
        $service = $this->serviceIn('GBP', 0);

        $this->actingAs($service->customer)->get(route('front.services.renew', ['service' => $service, 'gateway' => 'balance']))->assertRedirect();

        $this->assertSame('none', Invoice::sole()->paymethod);
    }

    public function test_each_listed_service_offers_the_gateways_that_accept_its_currency(): void
    {
        $customer = Customer::factory()->create();
        $accepted = $this->serviceIn('USD', customer: $customer);
        $refused = $this->serviceIn('GBP', customer: $customer);

        $response = $this->actingAs($customer)->get(route('front.services.index'))->assertOk();

        $response->assertSee(route('front.services.renew', ['service' => $accepted, 'gateway' => CurrencyBoundGatewayType::UUID]), false);
        $response->assertDontSee(route('front.services.renew', ['service' => $refused, 'gateway' => CurrencyBoundGatewayType::UUID]), false);
        $response->assertSee(route('front.services.renew', ['service' => $refused, 'gateway' => 'stripe']), false);
    }

    #[DataProvider('currencies')]
    public function test_a_subscription_takes_a_payment_method_that_accepts_the_currency(string $currency, bool $accepted): void
    {
        $service = $this->serviceIn($currency);
        $source = 'bound_'.$service->customer_id;

        $page = $this->actingAs($service->customer)->get(route('front.services.renewal', ['service' => $service]))->assertOk();
        $this->post(route('front.services.subscription', ['service' => $service]), ['paymentmethod' => $source])
            ->assertSessionHas($accepted ? 'success' : 'error');

        $this->assertSame($accepted, str_contains($page->getContent(), 'value="'.$source.'"'));
        $this->assertSame($accepted, Subscription::where('service_id', $service->id)->where('payment_method_id', $source)->exists());
    }

    #[DataProvider('currencies')]
    public function test_a_subscription_is_charged_only_in_an_accepted_currency(string $currency, bool $accepted): void
    {
        Notification::fake();
        $service = $this->serviceIn($currency);
        $subscription = Subscription::createOrUpdateForService($service, 'bound_'.$service->customer_id);

        $failure = null;
        try {
            $subscription->tryRenew();
        } catch (\Exception $e) {
            $failure = $e;
        }

        $this->assertPaid($accepted, $currency);
        $this->assertSame($accepted, $failure === null);
        Notification::assertSentToTimes($service->customer, SubscriptionFailedEmail::class, $accepted ? 0 : 1);
    }

    private function assertPaid(bool $paid, string $currency): void
    {
        $this->assertSame($paid ? [$currency] : [], CurrencyBoundGatewayType::$payments);
    }

    private function invoiceIn(string $currency, Customer $customer): Invoice
    {
        $invoice = $this->createInvoice(['currency' => $currency], $customer);
        InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'name' => 'Renewal', 'description' => 'Renewal', 'quantity' => 1,
            'unit_price_ht' => 100, 'unit_price_ttc' => 100, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);
        $invoice->recalculate();

        return $invoice->fresh();
    }

    private function serviceIn(string $currency, float $price = 10, ?Customer $customer = null): Service
    {
        $service = $this->createServiceModel(($customer ?? Customer::factory()->create())->id, prices: []);
        $service->update(['currency' => $currency, 'billing' => 'monthly']);
        $this->createPriceModel($service->id, $currency, ['monthly' => $price], 'service');

        return $service->fresh();
    }
}
