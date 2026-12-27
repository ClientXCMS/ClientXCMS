<?php

namespace Tests\Feature\Billing;

use App\Core\Environment\RuntimeEnvironment;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Billing\FacturXRenderer;
use App\Services\Billing\InvoiceService;
use App\Services\Store\ProductConfigurationPricingService;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use App\Services\Store\TaxRateResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ServiceNatureTest extends TestCase
{
    use RefreshDatabase;

    private const FRENCH_STORE = ['billing_vat_number' => 'FR32123456789', 'billing_country' => 'FR', 'billing_siren' => '123456789', 'billing_legal_name' => 'Hosting SAS', 'billing_address' => '1 rue du Test', 'billing_zipcode' => '69001', 'billing_city' => 'Lyon'];

    protected function setUp(): void
    {
        parent::setUp();
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        Setting::updateSettings([
            'store_vat_enabled' => 'true', 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'billing_mode' => 'proforma', 'billing_operation_category' => 'services', 'billing_vat_number' => 'BG123456789', 'billing_country' => 'BG',
        ]);
    }

    /** The rate of an online service, then the one of a service provided by a person. */
    #[DataProvider('customersOfABulgarianStore')]
    public function test_each_nature_is_invoiced_at_its_own_rate(array $customer, float $online, float $human, ?float $fixedOnline = null, ?float $fixedHuman = null): void
    {
        $this->assertRates($online, $human, $customer);

        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => 21]);
        $this->assertRates($fixedOnline ?? $online, $fixedHuman ?? $human, $customer);
    }

    public static function customersOfABulgarianStore(): array
    {
        $company = fn (string $country, ?string $number = null) => ['country' => $country, 'customer_type' => Customer::TYPE_BUSINESS, 'vat_number' => $number, 'vat_number_validated_at' => $number ? '2026-12-01' : null, 'company_country' => $number ? $country : null];

        return [
            'individual outside the Union' => [['country' => 'US'], 0, 20, 0, 21],
            'individual of another member state' => [['country' => 'DE'], 19, 20, 21, 21],
            'individual of the same state' => [['country' => 'BG'], 20, 20, 21, 21],
            'company outside the Union' => [$company('CH'), 0, 0],
            'association outside the Union' => [['country' => 'US', 'customer_type' => Customer::TYPE_ASSOCIATION], 0, 0],
            'company of another member state, number confirmed' => [$company('DE', 'DE123456789'), 0, 0],
            'company of another member state, number not confirmed' => [$company('DE'), 19, 19, 21, 21],
        ];
    }

    #[TestWith([TaxesService::VAT_PERCENT_METADATA_KEY, '12', 12.0, 'standard'])]
    #[TestWith([TaxesService::VAT_DISABLED_METADATA_KEY, 'true', 0.0, 'zero'])]
    public function test_the_own_rate_of_a_customer_wins_over_the_nature(string $key, string $value, float $rate, string $category): void
    {
        $customer = $this->customer();
        $customer->attachMetadata($key, $value);

        $this->assertEquals($rate, TaxesService::getVatPercent(null, $customer->fresh(), ServiceNature::Human));
        $this->assertSame($category, InvoiceService::createInvoiceFromProduct($customer->fresh(), $this->humanProduct(), 'monthly', 'USD')->items()->sole()->tax_category);
    }

    #[TestWith(['FR', 20.0])]
    #[TestWith(['RE', 8.5])]
    #[TestWith(['DE', 20.0])]
    public function test_a_french_number_covers_the_departments_that_have_their_own_rate(string $country, float $rate): void
    {
        Setting::updateSettings(['billing_vat_number' => 'FR32123456789', 'billing_country' => $country]);

        $this->assertEquals($rate, TaxesService::getVatPercent(null, $this->customer(), ServiceNature::Human));
    }

    public function test_a_store_without_the_number_of_a_member_state_keeps_its_rates(): void
    {
        Setting::updateSettings(['billing_vat_number' => null, 'store_vat_rate_corrections' => json_encode([['country' => 'CH', 'rate' => 8.1, 'from' => '2024-01-01', 'source' => 'Law']])]);

        $this->assertRates(8.1, 8.1, ['country' => 'CH']);
    }

    /** A price shown, a basket and its invoice that disagree make the customer pay something else than announced. */
    #[TestWith([TaxesService::MODE_TAX_EXCLUDED, 330.0, 26.0, 356.0])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED, 308.34, 21.66, 330.0])]
    public function test_the_basket_and_its_invoice_share_the_tax_of_both_natures(string $mode, float $net, float $tax, float $total): void
    {
        Setting::updateSettings(['store_mode_tax' => $mode]);
        $customer = $this->customer();
        $this->be($customer, 'web');
        $basket = Basket::create(['user_id' => $customer->id, 'uuid' => 'nature', 'ip_address' => '127.0.0.1']);
        $online = $this->createProductModel('active', 5, ['monthly' => 200]);
        [$human, $option] = $this->humanProductWithOption();
        BasketRow::create(['basket_id' => $basket->id, 'product_id' => $online->id, 'billing' => 'monthly', 'currency' => 'USD', 'quantity' => 1, 'options' => '[]']);
        BasketRow::create(['basket_id' => $basket->id, 'product_id' => $human->id, 'billing' => 'monthly', 'currency' => 'USD', 'quantity' => 1, 'options' => json_encode([$option->key => 'value'])]);
        $basket = $basket->fresh();

        $this->assertEqualsWithDelta([$net, $tax, $total], [$basket->subtotal(), $basket->tax(), $basket->total()], 0.011);
        $this->assertEquals([0, 20], $basket->rows->map(fn (BasketRow $row) => $row->taxPercent())->all());

        $invoice = InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel())->fresh();

        $this->assertEqualsWithDelta([$net, $tax, $total], $this->amounts($invoice), 0.011);
        $this->assertSame(['out_of_scope', 'standard', 'standard'], $invoice->items->pluck('tax_category')->all());
        $this->assertSame([ServiceNature::Online, ServiceNature::Human, ServiceNature::Human], $invoice->items->map(fn (InvoiceItem $item) => $item->serviceNature())->all());
    }

    #[TestWith([TaxesService::MODE_TAX_EXCLUDED, 130.0, 26.0, 156.0])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED, 108.34, 21.67, 130.0])]
    public function test_the_store_announces_the_price_of_the_nature_of_the_product(string $mode, float $net, float $tax, float $total): void
    {
        Setting::updateSettings(['store_mode_tax' => $mode, 'display_product_price' => TaxesService::PRICE_TTC]);
        $this->be($this->customer(), 'web');
        [$product, $option] = $this->humanProductWithOption();

        $preview = app(ProductConfigurationPricingService::class)->preview($product, 'monthly', 'USD', [$option->key => 'value']);

        $this->assertEqualsWithDelta([$net, $tax, $total], [$preview['totals']['first_payment_ht'], $preview['totals']['tax'], $preview['totals']['total']], 0.011);
        $this->assertEquals(20, $preview['tax_rate']);
        $announced = $mode === TaxesService::MODE_TAX_EXCLUDED ? 120 : 100;
        foreach ([$product->getPriceByCurrency('USD', 'monthly'), $product->getFirstPrice(), $product->pricingAvailable('USD')[0]] as $price) {
            $this->assertEqualsWithDelta($announced, $price->getPriceByDisplayMode(), 0.011);
        }
        $this->assertEquals(20, $product->group->startPrice('monthly', 'USD')->taxRate());
    }

    public function test_a_renewal_follows_the_product_even_once_it_is_deleted(): void
    {
        [$product, $option] = $this->humanProductWithOption();
        $service = $this->service($product, []);
        $service->configoptions()->create(['config_option_id' => $option->id, 'key' => $option->key, 'value' => 'value', 'quantity' => 1, 'expires_at' => $service->expires_at]);
        $this->createPriceModel($service->configoptions()->sole()->id, 'USD', ['monthly' => 10], 'config_options_service');
        $this->createPriceModel($service->id, 'USD', ['monthly' => 100], 'service');

        $product->delete();

        $this->assertEquals([110, 22, 132], $this->amounts(InvoiceService::createInvoiceFromService($service->fresh())->fresh()));

        $announced = fn (ServiceNature $nature) => $option->fresh()->getPriceLines($service->customer, $nature)[0]['prices']['USD']['monthly'];
        $this->assertStringContainsString('12', $announced(ServiceNature::Human));
        $this->assertStringContainsString('10', $announced(ServiceNature::Online));

        Setting::updateSettings(['store_mode_tax' => TaxesService::MODE_TAX_INCLUDED]);
        $this->be($service->customer, 'web');
        $this->assertStringContainsString(formatted_price(8.33, 'USD'), $service->fresh()->configoptions()->sole()->formattedPrice('USD'));
    }

    /** The renewal forced by an upgrade is already the one of the new product. */
    #[TestWith([20, 0.0])]
    #[TestWith([1, 20.0])]
    public function test_an_upgrade_follows_the_new_product(int $daysLeft, float $renewalTax): void
    {
        $service = $this->service($this->createProductModel('active', 5, ['monthly' => 50]), []);
        $service->update(['expires_at' => now()->addDays($daysLeft)->addHour()]);

        $invoice = InvoiceService::createInvoiceFromUpgrade($service->fresh(), $this->humanProduct())->fresh();

        $upgrade = $invoice->items->firstWhere('type', 'upgrade');
        $this->assertEquals([20, 'standard', ServiceNature::Human], [$upgrade->vat_rate, $upgrade->tax_category, $upgrade->serviceNature()]);
        $this->assertEqualsWithDelta($renewalTax + $upgrade->unit_price_ht * 0.2, (float) $invoice->tax, 0.011);
    }

    /** The rate of the invoice would change without anyone touching it. */
    public function test_a_line_keeps_the_nature_it_was_written_with(): void
    {
        $product = $this->createProductModel('active', 5, ['monthly' => 100]);
        $before = InvoiceService::createInvoiceFromProduct($this->customer(), $product, 'monthly', 'USD');
        $product->setServiceNature(ServiceNature::Human);
        $after = InvoiceService::createInvoiceFromProduct($this->customer(), $product->fresh(), 'monthly', 'USD');
        $product->setServiceNature(ServiceNature::Online);

        foreach ([[$before, ServiceNature::Online, 0], [$after, ServiceNature::Human, 20]] as [$invoice, $nature, $tax]) {
            $invoice = $invoice->fresh();
            $invoice->recalculate();
            $this->assertSame($nature, $invoice->items->sole()->serviceNature());
            $this->assertEquals($tax, $invoice->tax);
        }
    }

    /** Extensions write such lines: they are read as they were, and keep their other data. */
    public function test_a_line_whose_data_is_already_encoded_is_still_written(): void
    {
        $invoice = Invoice::factory()->create(['customer_id' => $this->customer()->id]);
        foreach ([$this->createProductModel(), $this->humanProduct()] as $product) {
            $invoice->items()->create(['name' => 'Line', 'description' => 'Line', 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => 120, 'type' => 'service', 'related_id' => $product->id, 'data' => json_encode(['billing' => 'monthly'])]);
        }

        $this->assertEquals(['{"billing":"monthly"}', ['service_nature' => 'human', 'billing' => 'monthly']], $invoice->items()->get()->pluck('data')->all());
    }

    public function test_the_service_delivered_does_not_keep_the_nature_of_the_line(): void
    {
        $invoice = InvoiceService::createInvoiceFromProduct($this->customer(), $this->humanProduct(), 'monthly', 'USD', ['note' => 'kept']);

        [$service] = InvoiceService::createServicesFromInvoiceItem($invoice, $invoice->items()->sole());

        $this->assertSame(['note' => 'kept'], $service->fresh()->data);
    }

    /** The schema of the electronic invoice refuses category O next to another one, and asks an exempt line for its reason. */
    public function test_a_mixed_electronic_invoice_says_why_a_part_has_no_tax(): void
    {
        Setting::updateSettings(self::FRENCH_STORE);
        $invoice = InvoiceService::createInvoiceFromProduct($this->customer(), $this->createProductModel('active', 5, ['monthly' => 100]), 'monthly', 'USD');
        $line = InvoiceService::createInvoiceFromProduct($this->customer(), $this->humanProduct(50), 'monthly', 'USD')->items()->sole();
        $line->update(['invoice_id' => $invoice->id]);
        $invoice->unsetRelation('items')->recalculate();
        $invoice = $invoice->fresh();
        $creditNote = CreditNote::create(['credit_note_number' => 'AV-2026-0002', 'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'amount' => 150, 'tax' => 10, 'currency' => 'USD']);

        foreach ([$invoice, $creditNote] as $document) {
            $rendered = (new FacturXRenderer)->render($document);

            $this->assertSame([10.0], array_map('floatval', $this->elements($rendered->xml, 'TaxTotalAmount')));
            $this->assertEqualsCanonicalizing(['E', 'S'], array_values(array_unique($this->elements($rendered->xml, 'CategoryCode'))));
            $this->assertSame([__('einvoicing.out_of_scope')], $this->elements($rendered->xml, 'ExemptionReason'));
            $this->assertStringNotContainsString('ExemptionReasonCode', $rendered->xml);
            $this->assertStringContainsString('schemeID="VA">FR32123456789<', $rendered->xml);
        }
        // The rate is also written under each line of the invoice, and the credit note has a single line.
        foreach ([[$invoice, 2], [$creditNote, 1]] as [$document, $times]) {
            $text = preg_replace('/\s+/', ' ', (new Parser)->parseContent($document->generatePdf(false)->output())->getText());
            $this->assertStringContainsString(__('einvoicing.out_of_scope').' ('.$invoice->items[0]->name.')', $text);
            foreach (['0' => 100, '20' => 50] as $rate => $base) {
                $this->assertSame($times, substr_count($text, __('store.vat')." $rate %"));
                $this->assertStringContainsString(__('store.vat')." $rate % (".formatted_price($base, 'USD').')', $text);
            }
        }
        $this->assertSame([], $invoice->forceFill(['tax' => 9])->taxesByRate(), 'rates that do not explain the tax recorded');
    }

    /** A price announced to a visitor at the rate of another country is not the one asked at the end of the order. */
    public function test_a_visitor_sees_the_work_of_a_person_at_the_rate_of_the_store(): void
    {
        Setting::updateSettings(['billing_vat_number' => 'DE136695976', 'billing_country' => 'DE']);

        $this->assertEquals([20, 19], [tax_percent(), tax_percent(null, null, ServiceNature::Human)]);
    }

    public function test_an_invoice_with_a_single_rate_keeps_a_single_line_of_tax(): void
    {
        $invoice = InvoiceService::createInvoiceFromProduct($this->customer(), $this->humanProduct(), 'monthly', 'USD')->fresh();

        $this->assertSame([], $invoice->taxesByRate());
    }

    public function test_a_line_is_out_of_scope_only_when_its_nature_is(): void
    {
        $customer = $this->customer();

        $this->assertTrue(app(TaxRateResolver::class)->isOutsideUnion($customer));
        $this->assertFalse(app(TaxRateResolver::class)->isOutsideUnion($customer, ServiceNature::Human));
    }

    private function assertRates(float $online, float $human, array $customer): void
    {
        foreach ([[ServiceNature::Online, $online], [ServiceNature::Human, $human]] as [$nature, $rate]) {
            $product = $this->createProductModel('active', 5, ['monthly' => 100]);
            $product->setServiceNature($nature);
            $invoice = InvoiceService::createInvoiceFromProduct($this->customer($customer), $product->fresh(), 'monthly', 'USD')->fresh();
            $this->assertEqualsWithDelta([100, $rate, 100 + $rate], $this->amounts($invoice), 0.001, $nature->value);
        }
    }

    private function customer(array $customer = ['country' => 'US']): Customer
    {
        $owner = Customer::factory()->create();
        $owner->forceFill($customer + ['customer_type' => Customer::TYPE_INDIVIDUAL, 'vat_number' => null, 'vat_number_validated_at' => null, 'company_country' => null])->saveQuietly();

        return $owner->fresh();
    }

    private function humanProduct(float $price = 100): Product
    {
        $product = $this->createProductModel('active', 5, ['monthly' => $price]);
        $product->setServiceNature(ServiceNature::Human);

        return $product->fresh();
    }

    private function humanProductWithOption(): array
    {
        [$product, $option] = $this->createProductModelWithOption('active', 5, ['monthly' => 100, 'setup_monthly' => 20]);
        $product->setServiceNature(ServiceNature::Human);

        return [$product->fresh(), $option];
    }

    private function service(Product $product, array $prices): Service
    {
        $service = $this->createServiceModel($this->customer()->id, 'active', $prices);
        $service->update(['product_id' => $product->id, 'billing' => 'monthly']);

        return $service;
    }

    private function elements(string $xml, string $element): array
    {
        preg_match_all('#<ram:'.$element.'(?: [^>]*)?>([^<]+)</ram:'.$element.'>#', $xml, $matches);

        return $matches[1];
    }

    private function amounts(Invoice $invoice): array
    {
        return array_map('floatval', [$invoice->subtotal, $invoice->tax, $invoice->total]);
    }
}
