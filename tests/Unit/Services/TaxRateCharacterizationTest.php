<?php

namespace Tests\Unit\Services;

use App\DTO\Store\ProductPriceDTO;
use App\Models\Account\Customer;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class TaxRateCharacterizationTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureVat();
    }

    public function test_disabled_vat_gives_zero_even_for_an_explicit_country(): void
    {
        $this->configureVat(enabled: false);

        $this->assertEquals(0, TaxesService::getVatPercent('DE'));
        $this->assertEquals(0, TaxesService::getVatPercent(null, $this->customer('DE')));
    }

    public function test_an_explicit_country_ignores_the_fixed_rate_and_the_customer(): void
    {
        $this->configureVat(fixedRate: 21);
        $customer = $this->customer('BE', [TaxesService::VAT_DISABLED_METADATA_KEY => 'true']);

        $this->assertEquals(19, TaxesService::getVatPercent('de', $customer));
    }

    public function test_a_country_outside_the_table_is_taxed_at_twenty(): void
    {
        $this->assertEquals(20, TaxesService::getVatPercent('US'));
        $this->assertEquals(20, TaxesService::getVatPercent(null, $this->customer('CH')));
    }

    public function test_the_fixed_rate_applies_after_the_rules_of_the_customer(): void
    {
        $this->configureVat(fixedRate: 21);

        $this->assertEquals(21, TaxesService::getVatPercent());
        $this->assertEquals(21, TaxesService::getVatPercent(null, $this->customer('DE')));
        $this->assertEquals(0, TaxesService::getVatPercent(null, $this->customer('DE', [TaxesService::VAT_DISABLED_METADATA_KEY => 'true'])));
        $this->assertEquals(5.5, TaxesService::getVatPercent(null, $this->customer('DE', [TaxesService::VAT_PERCENT_METADATA_KEY => '5.5'])));
    }

    public function test_a_customer_is_taxed_at_the_rate_of_their_country(): void
    {
        $this->assertEquals(19, TaxesService::getVatPercent(null, $this->customer('DE')));
        $this->assertEquals(21, TaxesService::getVatPercent(null, $this->customer('BE')));
    }

    public function test_an_exempt_customer_pays_no_vat(): void
    {
        $customer = $this->customer('DE', [TaxesService::VAT_DISABLED_METADATA_KEY => 'true']);

        $this->assertEquals(0, TaxesService::getVatPercent(null, $customer));
    }

    public function test_a_customer_rate_wins_over_their_exemption_and_their_country(): void
    {
        $customer = $this->customer('DE', [
            TaxesService::VAT_PERCENT_METADATA_KEY => '5.5',
            TaxesService::VAT_DISABLED_METADATA_KEY => 'true',
        ]);

        $this->assertEquals(5.5, TaxesService::getVatPercent(null, $customer));
    }

    public function test_a_visitor_is_taxed_at_the_rate_of_the_default_country(): void
    {
        $this->assertGuest();
        $this->assertEquals(20, TaxesService::getVatPercent());

        $this->putEnvironment(['STORE_VAT_COUNTRY' => 'BE']);

        $this->assertEquals(21, TaxesService::getVatPercent());
        $this->assertEquals(21.0, tax_percent());
    }

    public function test_the_logged_in_customer_is_used_when_none_is_given(): void
    {
        $this->actingAs($this->customer('DE'));

        $this->assertEquals(19, TaxesService::getVatPercent());
        $this->assertSame(19.0, tax_percent());
        $this->assertEquals(119, TaxesService::getPriceWithVat(100));
    }

    public function test_a_given_customer_wins_over_the_logged_in_one(): void
    {
        $this->actingAs($this->customer('DE'));

        $this->assertEquals(21, TaxesService::getVatPercent(null, $this->customer('BE')));
    }

    public function test_a_staff_session_alone_is_taxed_as_a_visitor(): void
    {
        $this->actingAs($this->createAdminModel(), 'admin');

        $this->assertEquals(20, TaxesService::getVatPercent());
    }

    public function test_a_price_entered_without_tax_follows_the_logged_in_customer(): void
    {
        $guest = new ProductPriceDTO(100, 10, 'EUR', 'monthly');
        $this->assertEqualsWithDelta(120, $guest->priceTTC(), 0.001);
        $this->assertEqualsWithDelta(22, $guest->taxAmount(), 0.001);

        $this->actingAs($this->customer('DE'));
        $price = new ProductPriceDTO(100, 10, 'EUR', 'monthly');

        $this->assertSame(100.0, $price->priceHT());
        $this->assertEqualsWithDelta(119, $price->priceTTC(), 0.001);
        $this->assertEqualsWithDelta(11.9, $price->setupTTC(), 0.001);
        $this->assertEqualsWithDelta(20.9, $price->taxAmount(), 0.001);
        $this->assertSame(19.0, $price->taxRate());
        $this->assertEqualsWithDelta(110, $price->billableAmount(), 0.001);
    }

    public function test_a_price_entered_with_tax_keeps_its_total_and_follows_the_logged_in_customer(): void
    {
        $guest = new ProductPriceDTO(119, 0, 'EUR', 'monthly', null, TaxesService::MODE_TAX_INCLUDED);
        $this->assertSame(99.17, $guest->priceHT());
        $this->assertSame(119.0, $guest->priceTTC());

        $this->actingAs($this->customer('DE'));
        $price = new ProductPriceDTO(119, 0, 'EUR', 'monthly', null, TaxesService::MODE_TAX_INCLUDED);

        $this->assertSame(100.0, $price->priceHT());
        $this->assertSame(119.0, $price->priceTTC());
        $this->assertEqualsWithDelta(19, $price->taxAmount(), 0.001);
        $this->assertEqualsWithDelta(100, $price->billableAmount(), 0.001);
    }

    private function configureVat(bool $enabled = true, ?int $fixedRate = null): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', $enabled);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED);
        $settings->save();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => $fixedRate, 'STORE_VAT_COUNTRY' => null]);
    }

    private function customer(string $country, array $metadata = []): Customer
    {
        $customer = Customer::factory()->create(['country' => $country, 'customer_type' => Customer::TYPE_INDIVIDUAL]);
        foreach ($metadata as $key => $value) {
            $customer->attachMetadata($key, $value);
        }

        return $customer->fresh();
    }
}
