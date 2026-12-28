<?php

namespace Tests\Feature\Core\Gateway;

use App\Core\Environment\RuntimeEnvironment;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\FakeStripeHttpClient;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class StripeTaxRateTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private Gateway $gateway;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED);
        $settings->save();
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_rate');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_rate');
        $this->gateway = $this->createGateway('stripe');
        $this->fakeStripe();
    }

    #[TestWith([TaxesService::MODE_TAX_EXCLUDED])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED])]
    public function test_the_rate_sent_is_the_one_of_the_lines_and_not_of_the_customer_of_today(string $mode): void
    {
        Setting::updateSettings(['store_mode_tax' => $mode]);
        $invoice = $this->issued(['100' => 19], 'DE');
        $invoice->customer->update(['country' => 'BE']);

        $this->assertSame([['amount' => 11900, 'rates' => ['txr_created']]], $this->pay($invoice));
        $this->assertSame([['country' => 'DE', 'percentage' => 19.0, 'inclusive' => true]], $this->createdRates());
    }

    public function test_an_invoice_with_several_rates_is_paid_with_one_line_per_rate(): void
    {
        $invoice = $this->issued(['100' => 20, '50' => 0, '10' => 5.5]);

        $this->assertSame([
            ['amount' => 12000, 'rates' => ['txr_created']],
            ['amount' => 5000, 'rates' => []],
            ['amount' => 1055, 'rates' => ['txr_created']],
        ], $this->pay($invoice));
        $this->assertSame([20.0, 5.5], array_column($this->createdRates(), 'percentage'));
    }

    public function test_the_lines_of_a_partly_paid_invoice_add_up_to_what_is_still_due(): void
    {
        $invoice = $this->issued(['100' => 20, '50' => 0, '10' => 5.5]);
        $invoice->forceFill(['balance' => 33.33])->saveQuietly();

        $lines = $this->pay($invoice);

        $this->assertCount(3, $lines);
        $this->assertSame(14722, $invoice->fresh()->amountInMinorUnits());
        $this->assertSame(14722, array_sum(array_column($lines, 'amount')));
        $this->assertSame(9785, $lines[0]['amount']);
    }

    /** The receipt names the state the tax is paid to: Senegal has no rate of 20 %. */
    public function test_a_service_provided_by_a_person_abroad_sends_the_rate_of_the_state_of_the_store(): void
    {
        Setting::updateSettings(['billing_vat_number' => 'FR40303265045', 'billing_country' => 'FR']);
        $invoice = $this->issued(['100' => 0, '60' => 20], 'SN');
        $invoice->items()->toBase()->where('unit_price_ht', 60)->update(['data' => json_encode(['service_nature' => 'human'])]);

        $this->assertSame([['amount' => 10000, 'rates' => []], ['amount' => 7200, 'rates' => ['txr_created']]], $this->pay($invoice));
        $this->assertSame([['country' => 'FR', 'percentage' => 20.0, 'inclusive' => true]], $this->createdRates());
    }

    public function test_an_invoice_without_tax_sends_no_rate(): void
    {
        $this->assertSame([['amount' => 10000, 'rates' => []]], $this->pay($this->issued(['100' => 0])));
        $this->assertSame([], $this->requestsTo('/v1/tax_rates'));
    }

    public function test_lines_that_do_not_explain_the_tax_of_the_invoice_send_no_rate(): void
    {
        $invoice = $this->issued(['100' => 19], 'DE');
        $invoice->items()->toBase()->update(['vat_rate' => 7]);

        $this->assertSame([['amount' => 11900, 'rates' => []]], $this->pay($invoice));
        $this->assertSame([], $this->requestsTo('/v1/tax_rates'));
    }

    public function test_a_line_written_before_the_rates_were_stored_sends_the_rate_of_its_amounts(): void
    {
        $invoice = $this->issued(['100' => 19], 'DE');
        $invoice->items()->toBase()->update(['vat_rate' => null]);
        $invoice->customer->update(['country' => 'BE']);

        $this->assertSame([['amount' => 11900, 'rates' => ['txr_created']]], $this->pay($invoice));
        $this->assertSame([['country' => 'DE', 'percentage' => 19.0, 'inclusive' => true]], $this->createdRates());
    }

    #[TestWith([TaxesService::MODE_TAX_EXCLUDED])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED])]
    public function test_a_rate_already_known_by_stripe_is_used_again(string $mode): void
    {
        Setting::updateSettings(['store_mode_tax' => $mode]);
        $this->fakeStripe([
            ['id' => 'txr_exclusive', 'object' => 'tax_rate', 'country' => 'DE', 'percentage' => 19, 'active' => true, 'inclusive' => false],
            ['id' => 'txr_known', 'object' => 'tax_rate', 'country' => 'DE', 'percentage' => 19, 'active' => true, 'inclusive' => true],
        ]);

        $this->assertSame([['amount' => 11900, 'rates' => ['txr_known']]], $this->pay($this->issued(['100' => 19], 'DE')));
        $this->assertSame([], $this->createdRates());
        $this->assertSame(100, $this->requestsTo('/v1/tax_rates')[0][2]['limit']);
    }

    public function test_a_rate_refused_by_stripe_does_not_stop_the_payment(): void
    {
        $this->fakeStripe([], 400);

        $this->assertSame([['amount' => 12000, 'rates' => []]], $this->pay($this->issued(['100' => 20])));
    }

    #[TestWith(['exempt', []])]
    #[TestWith(['reverse', []])]
    #[TestWith(['none', ['txr_created']])]
    public function test_a_customer_stripe_does_not_tax_still_pays_the_amount_of_the_invoice(string $exemption, array $rates): void
    {
        $this->fakeStripe([], 200, $exemption);

        $this->assertSame([['amount' => 12000, 'rates' => $rates]], $this->pay($this->issued(['100' => 20])));
    }

    private function fakeStripe(array $rates = [], int $rateStatus = 200, ?string $exemption = null): void
    {
        $this->stripe = new class($rates, $rateStatus, array_filter(['tax_exempt' => $exemption])) extends FakeStripeHttpClient
        {
            public function __construct(private array $rates, int $rateStatus, array $customer)
            {
                parent::__construct(['object' => 'list', 'data' => []], [
                    '/v1/customers/search' => ['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => []],
                    '/v1/customers' => ['id' => 'cus_rate', 'object' => 'customer', 'metadata' => []] + $customer,
                    '/v1/checkout/sessions' => ['id' => 'cs_rate', 'object' => 'checkout.session', 'url' => 'https://checkout.example.com/cs_rate'],
                    '/v1/tax_rates' => ['id' => 'txr_created', 'object' => 'tax_rate', 'error' => ['message' => 'refused']],
                ], 200, ['/v1/tax_rates' => $rateStatus]);
            }

            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                $response = parent::request($method, $absUrl, $headers, $params, $hasFile);
                if ($method === 'get' && str_ends_with($absUrl, '/v1/tax_rates')) {
                    $response = [json_encode(['object' => 'list', 'url' => '/v1/tax_rates', 'has_more' => false, 'data' => $this->rates]), 200, []];
                }

                return $response;
            }
        };
        ApiRequestor::setHttpClient($this->stripe);
    }

    private function issued(array $rates, string $country = 'FR'): Invoice
    {
        $customer = Customer::factory()->create(['country' => $country]);
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'EUR', 'balance' => 0, 'issued_at' => null]);
        $invoice->items()->forceDelete();
        foreach ($rates as $amount => $rate) {
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => 1, 'unit_price_ht' => $amount, 'unit_price_ttc' => $amount * (1 + $rate / 100), 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => $rate]);
        }
        $invoice = Invoice::find($invoice->id);
        $invoice->recalculate();
        $invoice->forceFill(['issued_at' => now(), 'billing_snapshot' => ['tax' => ['country' => $country]]])->saveQuietly();

        return $invoice->fresh();
    }

    /**
     * @return array<int, array{amount: int, rates: array<int, string>}> what the checkout page charges
     */
    private function pay(Invoice $invoice): array
    {
        $response = $this->gateway->createPayment($invoice->fresh(), Request::create('/'));

        $this->assertSame('https://checkout.example.com/cs_rate', $response->getTargetUrl());

        return array_map(fn (array $line) => ['amount' => $line['price_data']['unit_amount'], 'rates' => $line['tax_rates'] ?? []], $this->requestsTo('/v1/checkout/sessions')[0][2]['line_items']);
    }

    private function requestsTo(string $path): array
    {
        return array_values(array_filter($this->stripe->requests, fn (array $request) => parse_url($request[1], PHP_URL_PATH) === $path));
    }

    private function createdRates(): array
    {
        $created = array_filter($this->requestsTo('/v1/tax_rates'), fn (array $request) => $request[0] === 'post');

        return array_values(array_map(fn (array $request) => ['country' => $request[2]['country'], 'percentage' => (float) $request[2]['percentage'], 'inclusive' => filter_var($request[2]['inclusive'], FILTER_VALIDATE_BOOL)], $created));
    }
}
