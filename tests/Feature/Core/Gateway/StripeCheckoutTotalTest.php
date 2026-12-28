<?php

namespace Tests\Feature\Core\Gateway;

use App\Models\Admin\Setting;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class StripeCheckoutTotalTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    #[TestWith([TaxesService::MODE_TAX_EXCLUDED, 'none'])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED, 'none'])]
    #[TestWith([TaxesService::MODE_TAX_EXCLUDED, 'exempt'])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED, 'reverse'])]
    public function test_a_checkout_session_has_the_total_of_its_invoice(string $mode, string $exemption): void
    {
        Setting::updateSettings(['store_mode_tax' => $mode]);
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_total');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_total');
        $stripe = $this->fakeStripe($exemption);
        $invoice = $this->createInvoice(['total' => 120, 'subtotal' => 100, 'tax' => 20]);

        $this->createGateway('stripe')->createPayment($invoice, Request::create('/'));

        $this->assertSame([12000], $stripe->totals);
    }

    /** Stripe shows its rate next to the amount paid: the one of the lines, or none when they have two. */
    #[TestWith([['human'], '20'])]
    #[TestWith([['online', 'human'], null])]
    public function test_the_rate_shown_by_stripe_is_the_one_of_the_lines(array $natures, ?string $rate): void
    {
        Setting::updateSettings(['store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'billing_mode' => 'proforma', 'billing_vat_number' => 'BG123456789']);
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_total');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_total');
        $stripe = $this->fakeStripe('none');
        $invoice = $this->createInvoice(['total' => 0, 'subtotal' => 0, 'tax' => 0]);
        $invoice->customer->update(['country' => 'US']);
        foreach ($natures as $nature) {
            $invoice->items()->create(['name' => $nature, 'description' => $nature, 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => $nature === 'human' ? 120 : 100, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'custom_item', 'data' => ['service_nature' => $nature]]);
        }
        $invoice->unsetRelation('items')->recalculate();

        $this->createGateway('stripe')->createPayment($invoice->fresh(), Request::create('/'));

        $this->assertSame([$rate === null ? null : [$rate, 'BG']], $stripe->shown);
    }

    /**
     * Charges as https://docs.stripe.com/billing/taxes/tax-rates says: an exclusive rate is added to the price, and an
     * inclusive one is taken off for a customer who is not taxed.
     */
    private function fakeStripe(string $exemption): ClientInterface
    {
        $stripe = new class($exemption) implements ClientInterface
        {
            public array $totals = [];

            public array $shown = [];

            // The rate an earlier version created in a store that shows its prices without tax.
            private array $rates = ['txr_exclusive' => ['id' => 'txr_exclusive', 'object' => 'tax_rate', 'country' => 'FR', 'percentage' => 20, 'active' => true, 'inclusive' => false]];

            public function __construct(private string $exemption) {}

            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                $customer = ['id' => 'cus_total', 'object' => 'customer', 'tax_exempt' => $this->exemption, 'metadata' => []];
                $body = match (parse_url($absUrl, PHP_URL_PATH).($method === 'post' ? '#post' : '')) {
                    '/v1/customers/search' => ['object' => 'search_result', 'url' => '/v1/customers/search', 'has_more' => false, 'data' => [$customer]],
                    '/v1/tax_rates' => ['object' => 'list', 'url' => '/v1/tax_rates', 'has_more' => false, 'data' => array_values($this->rates)],
                    '/v1/tax_rates#post' => $this->rates['txr_created'] = ['id' => 'txr_created', 'object' => 'tax_rate', 'inclusive' => filter_var($params['inclusive'], FILTER_VALIDATE_BOOL)] + $params,
                    '/v1/checkout/sessions#post' => $this->open($params['line_items'][0]),
                };

                return [json_encode($body), 200, []];
            }

            private function open(array $line): array
            {
                $price = $line['price_data']['unit_amount'];
                $rate = $this->rates[$line['tax_rates'][0] ?? ''] ?? null;
                $this->shown[] = $rate === null ? null : [(string) $rate['percentage'], $rate['country']];
                $taxed = $this->exemption === 'none';
                $this->totals[] = (int) round(match (true) {
                    $rate === null || $rate['inclusive'] === $taxed => $price,
                    $rate['inclusive'] => $price / 1.2,
                    default => $taxed ? $price * 1.2 : $price,
                });

                return ['id' => 'cs_total', 'object' => 'checkout.session', 'url' => 'https://checkout.example.com/cs_total'];
            }
        };
        ApiRequestor::setHttpClient($stripe);

        return $stripe;
    }
}
