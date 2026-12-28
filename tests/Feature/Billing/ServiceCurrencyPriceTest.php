<?php

namespace Tests\Feature\Billing;

use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Store\Pricing;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ServiceCurrencyPriceTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Setting::updateSettings(['store_currency' => 'USD']);
        $this->product = $this->createProductModel('active', 5, ['monthly' => 10, 'annually' => 100]);
    }

    public function test_a_service_without_a_price_in_its_currency_is_shown_without_one_and_not_renewed(): void
    {
        $service = $this->service();
        $refused = $service->missingRenewalPrice();
        $this->assertStringContainsString('EUR', $refused);

        $this->assertSame(__('client.services.price_unavailable'), $service->displayedPriceLabel());
        $this->assertSame([], $service->pricingAvailable());
        $this->assertFalse($service->hasPricesForCurrency('EUR'));
        foreach ([fn () => ServiceService::createRenewalInvoice($service, 'monthly'), fn () => InvoiceService::createInvoiceFromService($service)] as $renew) {
            $error = rescue($renew, fn (\Throwable $e) => $e, false);
            $this->assertInstanceOf(WrongPaymentException::class, $error);
            $this->assertSame($refused, $error->getMessage());
        }
        $draft = InvoiceService::createFreshInvoice($service->customer_id, 'EUR', '');
        $this->performAdminAction('POST', route('admin.invoices.draft', $draft), ['related' => 'service', 'related_id' => $service->id, 'name' => 'Service', 'unit_price_ttc' => 0, 'unit_setup_ttc' => 0, 'quantity' => 1])->assertSessionHas('error', $refused);

        $this->assertSame([[$draft->id], 0], [Invoice::pluck('id')->all(), $draft->items()->count()]);
        $this->assertNull($service->fresh()->invoice_id);
    }

    public function test_the_other_services_are_renewed_when_one_has_no_price(): void
    {
        $this->service()->update(['expires_at' => now()->addDay()]);
        $priced = $this->service('USD');
        $priced->update(['expires_at' => now()->addDay()]);

        $this->artisan('services:renewals')->assertSuccessful();

        $this->assertSame([$priced->fresh()->invoice_id], Invoice::pluck('id')->all());
        $this->assertEquals(10, Invoice::sole()->subtotal);
    }

    #[TestWith([['USD' => ['monthly' => 10]], 7, 7])]
    #[TestWith([['USD' => ['monthly' => 10], 'EUR' => ['monthly' => 12]], null, 12])]
    #[TestWith([['USD' => ['monthly' => 0]], null, 0])]
    public function test_a_service_renews_at_its_own_price_or_at_the_one_of_its_product_in_its_currency(array $prices, ?int $own, int $expected): void
    {
        $this->price($prices);
        $service = $this->service();
        if ($own !== null) {
            // The label is the currency of the store when the staff typed the amount.
            $this->createPriceModel($service->id, 'USD', ['monthly' => $own], 'service');
        }

        $renewal = ServiceService::createRenewalInvoice($service, 'monthly');

        $this->assertEquals([$expected, 'EUR'], [$renewal->subtotal, $renewal->currency]);
        $this->assertSame(formatted_price($service->getBillingPrice()->displayPrice(), 'EUR'), $service->displayedPriceLabel());
        $this->assertSame([true, false], [$service->hasPricesForCurrency('EUR'), $service->hasPricesForCurrency('GBP')]);
        $this->assertSame(['EUR'], collect($service->pricingAvailable())->pluck('currency')->unique()->all());
    }

    public function test_a_service_without_a_product_renews_at_its_own_price_whatever_its_label(): void
    {
        $service = $this->service();
        $service->update(['product_id' => null]);
        $this->createPriceModel($service->id, 'USD', ['monthly' => 7], 'service');

        $renewal = ServiceService::createRenewalInvoice($service->fresh(), 'monthly');

        $this->assertEquals([7, 'EUR'], [$renewal->subtotal, $renewal->currency]);
    }

    public function test_the_customer_only_chooses_a_period_sold_in_the_currency_of_the_service(): void
    {
        $this->price(['USD' => ['monthly' => 10, 'annually' => 100], 'EUR' => ['monthly' => 12, 'quarterly' => 30]]);
        $service = $this->service();
        $choose = fn (string $billing) => $this->actingAs($service->customer)->post(route('front.services.billing', ['service' => $service]), ['billing' => $billing]);

        $choose('annually')->assertSessionHasErrors('billing');
        $this->assertSame('monthly', $service->fresh()->billing);
        $choose('quarterly')->assertSessionHasNoErrors();
        $this->assertSame('quarterly', $service->fresh()->billing);
    }

    public function test_a_service_without_a_price_in_its_currency_has_no_upgrade(): void
    {
        $better = $this->createProductModel('active', 5, ['monthly' => 50]);
        $this->createPriceModel($better->id, 'EUR', ['monthly' => 50]);
        $service = $this->service();

        $this->assertFalse($service->canUpgrade());
        $this->createPriceModel($service->id, 'EUR', ['monthly' => 7], 'service');
        $this->assertTrue($service->fresh()->canUpgrade());
    }

    #[TestWith([['USD' => ['monthly' => 10]], 10, 1, 10])]
    #[TestWith([['USD' => ['monthly' => 10], 'EUR' => ['monthly' => 12]], 10, 1, 10])]
    #[TestWith([['USD' => ['monthly' => 10], 'EUR' => ['monthly' => 12]], 12, 0, 12])]
    #[TestWith([[], 10, 1, 10])]
    public function test_a_service_created_by_the_staff_renews_at_the_amount_typed(array $prices, int $typed, int $kept, int $expected): void
    {
        $this->price($prices);
        $data = ['name' => 'Service', 'customer_id' => $this->createCustomerModel()->id, 'type' => 'none', 'product_id' => $this->product->id, 'billing' => 'monthly', 'currency' => 'EUR', 'server_id' => 'none', 'expires_at' => now()->addMonth()->toDateTimeString(), 'create' => '1', 'pricing' => ['monthly' => ['price' => $typed]]];

        $this->performAdminAction('POST', route('admin.services.store'), $data)->assertSessionHasNoErrors();

        $service = Service::sole();
        $this->assertSame($kept, Pricing::where(['related_type' => 'service', 'related_id' => $service->id])->count());
        $this->assertEquals($expected, ServiceService::createRenewalInvoice($service, 'monthly')->subtotal);
    }

    public function test_the_staff_gives_a_price_to_a_service_that_has_none_in_its_currency(): void
    {
        $service = $this->service();

        $page = $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk();
        $this->assertMatchesRegularExpression('/<select id="billing".*?<option value="monthly"\s+selected/s', $page->getContent());
        $this->assertNull($page->viewData('pricing')->monthly);
        $form = ['customer_id' => $service->customer_id, 'name' => $service->name, 'type' => 'none', 'status' => 'active', 'billing' => 'monthly', 'product_id' => $this->product->id, 'server_id' => 'none', 'currency' => 'EUR', 'expires_at' => $service->expires_at->toDateTimeString(), 'pricing' => ['monthly' => ['price' => 9]]];
        $this->performAdminAction('PUT', route('admin.services.update', $service), $form)->assertSessionHasNoErrors();

        $this->assertEquals(9, ServiceService::createRenewalInvoice($service->fresh(), 'monthly')->subtotal);
    }

    public function test_the_form_of_a_service_shows_the_price_of_its_product_in_its_currency(): void
    {
        $this->price(['USD' => ['monthly' => 10], 'EUR' => ['monthly' => 12]]);

        $this->assertEquals([12, 'EUR'], [$this->service()->getPricing()->monthly, $this->service()->getPricing()->currency]);
        $this->assertEquals(10, $this->service('USD')->getPricing()->monthly);
    }

    private function service(string $currency = 'EUR'): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, 'active', []);
        $service->update(['product_id' => $this->product->id, 'currency' => $currency, 'billing' => 'monthly']);

        return $service->fresh();
    }

    private function price(array $prices): void
    {
        Pricing::where(['related_type' => 'product', 'related_id' => $this->product->id])->delete();
        foreach ($prices as $currency => $amounts) {
            $this->createPriceModel($this->product->id, $currency, $amounts);
        }
    }
}
