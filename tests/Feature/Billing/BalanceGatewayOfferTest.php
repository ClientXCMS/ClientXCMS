<?php

namespace Tests\Feature\Billing;

use App\Core\Gateway\BalanceType;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Store\Basket\BasketRow;
use App\Services\Core\LocaleService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class BalanceGatewayOfferTest extends TestCase
{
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
    }

    public function test_invoice_page_lists_the_balance_gateway_only_in_the_store_currency(): void
    {
        foreach (['EUR' => true, 'GBP' => false] as $currency => $offered) {
            [$customer, $invoice] = $this->invoiceIn($currency);

            $response = $this->actingAs($customer)->get(route('front.invoices.show', ['invoice' => $invoice]));
            // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
            while (ob_get_level() > 1) {
                ob_end_clean();
            }

            $response->assertOk();
            $this->assertOffered($offered, $response->viewData('gateways'), $currency);
        }
    }

    public static function invoiceCurrencies(): array
    {
        return ['store currency' => ['EUR', true], 'another currency' => ['GBP', false]];
    }

    #[DataProvider('invoiceCurrencies')]
    public function test_api_lists_the_balance_gateway_of_an_invoice_only_in_the_store_currency(string $currency, bool $offered): void
    {
        // Without lines: the API detail of an invoice with lines fails on a column renamed since (unit_price), a defect of its own.
        [$customer, $invoice] = $this->invoiceIn($currency, withLine: false);
        $token = $customer->createToken('client-api', ['client-api'])->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->getJson('/api/client/invoices/'.$invoice->uuid);

        $response->assertOk();
        $this->assertOffered($offered, collect($response->json('available_gateways')), $currency);
    }

    public function test_checkout_lists_the_balance_gateway_only_in_the_store_currency(): void
    {
        $customer = $this->createCustomerModel();
        $basket = $this->createBasketForCustomer($customer);
        BasketRow::create(['basket_id' => $basket->id, 'product_id' => $this->createProductModel()->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);

        foreach (['USD' => true, 'EUR' => false] as $storeCurrency => $offered) {
            Setting::updateSettings(['store_currency' => $storeCurrency]);

            $response = $this->actingAs($customer)->get(route('front.store.basket.checkout'));

            $response->assertOk();
            $this->assertSame('USD', $response->viewData('basket')->currency());
            $this->assertOffered($offered, $response->viewData('gateways'), "store in {$storeCurrency}");
        }
    }

    public function test_renewal_page_lists_the_balance_gateway_only_in_the_store_currency(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $this->assertSame('USD', $service->currency);

        foreach (['USD' => true, 'EUR' => false] as $storeCurrency => $offered) {
            Setting::updateSettings(['store_currency' => $storeCurrency]);

            $response = $this->actingAs($customer)->get(route('front.services.renewal', ['service' => $service->uuid]));

            $response->assertOk();
            $this->assertOffered($offered, $response->viewData('gateways'), "store in {$storeCurrency}");
        }
    }

    public function test_service_pages_list_the_balance_gateway_only_in_the_store_currency(): void
    {
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $this->createProductModel()->update(['sort_order' => 10]);
        $service = $this->createServiceModel($customer->id);
        $service->update(['product_id' => $product->id, 'status' => 'active']);
        $option = $this->createOptionModel();
        $service->configoptions()->create(['config_option_id' => $option->id, 'key' => $option->key, 'value' => '10', 'expires_at' => now()->addDays(10), 'quantity' => 1]);

        foreach (['front.services.show', 'front.services.options', 'front.services.upgrade'] as $page) {
            foreach (['USD' => true, 'EUR' => false] as $storeCurrency => $offered) {
                Setting::updateSettings(['store_currency' => $storeCurrency]);

                $response = $this->actingAs($customer)->get(route($page, ['service' => $service->uuid]));

                $response->assertOk();
                $this->assertOffered($offered, $response->viewData('gateways'), "{$page}, store in {$storeCurrency}");
            }
        }
    }

    public function test_balance_currency_is_compared_whatever_its_case(): void
    {
        Setting::updateSettings(['store_currency' => 'eur']);

        $this->assertTrue($this->invoiceIn('EUR')[1]->canPayWithBalance());
        $this->assertFalse($this->invoiceIn('GBP')[1]->canPayWithBalance());
    }

    private function assertOffered(bool $offered, iterable $gateways, string $case): void
    {
        $uuids = collect($gateways)->pluck('uuid');
        $this->assertContains('stripe', $uuids, "{$case}: the other gateways stay listed");
        $this->assertSame($offered, $uuids->contains(BalanceType::UUID), "{$case}: the balance is held in the store currency and only offered for it");
    }

    /**
     * @return array{0: Customer, 1: Invoice}
     */
    private function invoiceIn(string $currency, bool $withLine = true): array
    {
        $customer = Customer::factory()->create(['balance' => 500]);
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PENDING,
            'currency' => $currency,
            'issued_at' => null,
        ]);
        if ($withLine) {
            InvoiceItem::factory()->create([
                'invoice_id' => $invoice->id,
                'name' => 'Renewal', 'description' => 'Renewal', 'quantity' => 1,
                'unit_price_ht' => 100, 'unit_price_ttc' => 100, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
            ]);
            $invoice->recalculate();
        }

        return [$customer, $invoice->fresh()];
    }
}
