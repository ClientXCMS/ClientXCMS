<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceService;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class InvoiceLineTaxRateTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED);
        $settings->save();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_an_invoice_created_from_a_product_is_taxed_for_its_customer_without_a_session(): void
    {
        $customer = Customer::factory()->create(['country' => 'DE']);
        $product = $this->createProductModel('active', 1, ['monthly' => 100, 'setup_monthly' => 10]);
        $this->assertGuest();

        $invoice = InvoiceService::createInvoiceFromProduct($customer, $product, 'monthly', 'USD');

        $this->assertLineTaxedAt(19, 119, 11.9, $invoice);
    }

    public function test_an_invoice_created_from_a_product_ignores_the_customer_logged_in_the_same_browser(): void
    {
        $customer = Customer::factory()->create(['country' => 'DE']);
        $product = $this->createProductModel('active', 1, ['monthly' => 100, 'setup_monthly' => 10]);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $invoice = InvoiceService::createInvoiceFromProduct($customer, $product, 'monthly', 'USD');

        $this->assertLineTaxedAt(19, 119, 11.9, $invoice);
    }

    public function test_a_price_entered_with_tax_is_split_at_the_rate_of_the_invoice_customer(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_INCLUDED);
        $settings->save();
        $customer = Customer::factory()->create(['country' => 'DE']);
        $product = $this->createProductModel('active', 1, ['monthly' => 119, 'setup_monthly' => 11.9]);
        $this->assertGuest();

        $invoice = InvoiceService::createInvoiceFromProduct($customer, $product, 'monthly', 'USD');

        $item = $invoice->items()->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $item->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta(10, (float) $item->unit_setup_ht, 0.001);
        $this->assertLineTaxedAt(19, 119, 11.9, $invoice);
    }

    public function test_a_renewal_in_a_tax_included_store_is_split_at_the_rate_of_its_customer_without_a_session(): void
    {
        $this->enterPricesWithTax();
        $service = $this->createServiceModel(Customer::factory()->create(['country' => 'DE'])->id, 'active', ['monthly' => 119]);
        $this->assertGuest();

        $invoice = InvoiceService::createInvoiceFromService($service);

        $this->assertRenewalSplit(100, 119, $invoice);
        $this->assertEqualsWithDelta(119, (float) $invoice->fresh()->total, 0.001);
    }

    public function test_a_renewal_in_a_tax_included_store_ignores_the_customer_logged_in_the_same_browser(): void
    {
        $this->enterPricesWithTax();
        $service = $this->createServiceModel(Customer::factory()->create(['country' => 'DE'])->id, 'active', ['monthly' => 119]);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $invoice = InvoiceService::createInvoiceFromService($service);

        $this->assertRenewalSplit(100, 119, $invoice);
        $this->assertEqualsWithDelta(119, (float) $invoice->fresh()->total, 0.001);
    }

    public function test_a_renewed_option_in_a_tax_included_store_is_split_at_the_rate_of_the_customer(): void
    {
        $this->enterPricesWithTax();
        $service = $this->createServiceModel(Customer::factory()->create(['country' => 'DE'])->id, 'active', ['monthly' => 119]);
        $option = ConfigOptionService::create([
            'service_id' => $service->id,
            'config_option_id' => $this->createOptionModel('text', 'test', ['monthly' => 11.9])->id,
            'key' => 'test',
            'value' => 'test',
            'expires_at' => $service->expires_at,
        ]);
        $this->createPriceModel($option->id, 'USD', ['monthly' => 11.9], 'config_options_service');
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $invoice = InvoiceService::createInvoiceFromService($service);

        $line = $invoice->items()->where('type', 'config_option_service')->firstOrFail();
        $this->assertEqualsWithDelta(10, (float) $line->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta(11.9, (float) $line->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta(130.9, (float) $invoice->fresh()->total, 0.001);
    }

    public function test_a_renewal_at_a_given_price_is_split_at_the_rate_of_the_invoice_customer(): void
    {
        $this->enterPricesWithTax();
        $customer = Customer::factory()->create(['country' => 'DE']);
        $service = $this->createServiceModel($customer->id, 'active', ['monthly' => 119]);
        $invoice = InvoiceService::createFreshInvoice($customer->id, 'USD', 'Renewal at a given price');
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));
        $price = $this->createProductModel('active', 1, ['monthly' => 238])->getPriceByCurrency('USD', 'monthly');

        InvoiceService::appendServiceOnExistingInvoice($service, $invoice, 'monthly', $price);

        $this->assertRenewalSplit(200, 238, $invoice);
    }

    public function test_a_discounted_renewal_in_a_tax_included_store_is_split_at_the_rate_of_its_customer(): void
    {
        $this->enterPricesWithTax();
        $service = $this->createServiceModel(Customer::factory()->create(['country' => 'DE'])->id, 'active', ['monthly' => 119]);
        $service->attachMetadata('coupon_id', $this->createCouponModel('percent', ['monthly' => 10])->id);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $invoice = InvoiceService::createInvoiceFromService($service);

        $this->assertRenewalSplit(90, 107.1, $invoice);
    }

    public function test_a_renewal_in_a_tax_excluded_store_keeps_its_amounts(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create(['country' => 'DE'])->id, 'active', ['monthly' => 100]);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $invoice = InvoiceService::createInvoiceFromService($service);

        $this->assertRenewalSplit(100, 119, $invoice);
        $this->assertEqualsWithDelta(19, (float) $invoice->fresh()->tax, 0.001);
    }

    public function test_an_invoice_created_from_a_basket_ignores_the_customer_logged_in_the_same_browser(): void
    {
        $basket = $this->basketOf(Customer::factory()->create(['country' => 'DE']), ['monthly' => 100, 'setup_monthly' => 10]);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $invoice = InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());

        $this->assertBasketInvoice($invoice);
    }

    public function test_an_invoice_created_from_a_basket_in_a_tax_included_store_is_split_at_the_rate_of_its_owner(): void
    {
        $this->enterPricesWithTax();
        $basket = $this->basketOf(Customer::factory()->create(['country' => 'DE']), ['monthly' => 119, 'setup_monthly' => 11.9]);
        $this->assertGuest();

        $invoice = InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());

        $this->assertBasketInvoice($invoice);
    }

    public function test_a_customer_checking_out_their_own_basket_keeps_their_amounts(): void
    {
        $owner = Customer::factory()->create(['country' => 'DE']);
        $basket = $this->basketOf($owner, ['monthly' => 100, 'setup_monthly' => 10]);
        $this->actingAs($owner);

        $invoice = InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());

        $this->assertBasketInvoice($invoice);
    }

    public function test_a_basket_checked_out_again_rewrites_its_invoice_for_its_owner(): void
    {
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);
        $basket = $this->basketOf(Customer::factory()->create(['country' => 'DE']), ['monthly' => 100, 'setup_monthly' => 10]);
        $gateway = $this->createGatewayModel();
        $first = InvoiceService::createInvoiceFromBasket($basket, $gateway);
        $this->actingAs(Customer::factory()->create(['country' => 'LU']));

        $second = InvoiceService::createInvoiceFromBasket($basket->fresh(), $gateway);

        $this->assertTrue($second->is($first));
        $this->assertBasketInvoice($second);
    }

    private function enterPricesWithTax(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_INCLUDED);
        $settings->save();
    }

    private function assertRenewalSplit(float $priceHt, float $priceTtc, Invoice $invoice): void
    {
        $line = $invoice->items()->where('type', 'renewal')->firstOrFail();
        $this->assertEqualsWithDelta($priceHt, (float) $line->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta($priceTtc, (float) $line->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta(19, (float) $line->vat_rate, 0.001);
    }

    private function basketOf(Customer $owner, array $prices): Basket
    {
        $basket = $this->createBasketForCustomer($owner);
        $basket->rows()->create([
            'product_id' => $this->createProductModel('active', 10, $prices)->id,
            'quantity' => 1,
            'billing' => 'monthly',
            'currency' => 'USD',
        ]);

        return $basket->fresh();
    }

    private function assertBasketInvoice(Invoice $invoice): void
    {
        $line = $invoice->items()->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $line->unit_price_ht, 0.001);
        $this->assertEqualsWithDelta(10, (float) $line->unit_setup_ht, 0.001);
        $this->assertEqualsWithDelta(119, (float) $line->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta(11.9, (float) $line->unit_setup_ttc, 0.001);
        $invoice = $invoice->fresh();
        $this->assertEqualsWithDelta(110, (float) $invoice->subtotal, 0.001);
        $this->assertEqualsWithDelta(20.9, (float) $invoice->tax, 0.001);
        $this->assertEqualsWithDelta(130.9, (float) $invoice->total, 0.001);
    }

    private function assertLineTaxedAt(float $rate, float $priceTtc, float $setupTtc, $invoice): void
    {
        $item = $invoice->items()->firstOrFail();
        $this->assertEqualsWithDelta($priceTtc, (float) $item->unit_price_ttc, 0.001);
        $this->assertEqualsWithDelta($setupTtc, (float) $item->unit_setup_ttc, 0.001);
        $this->assertEqualsWithDelta($rate, (float) $item->vat_rate, 0.001);
        $this->assertEqualsWithDelta(20.9, (float) $invoice->fresh()->tax, 0.001);
    }
}
