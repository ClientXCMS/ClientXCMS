<?php

namespace Tests\Unit\Services;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxesServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_vat_price(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->save();
        $price = 100;
        $vat = 'FR';
        $expected = 20;

        $result = TaxesService::getVatPrice($price, $vat);

        $this->assertEquals($expected, $result);
    }

    public function test_get_vat_price_with_invalid_iso(): void
    {
        $price = 100;
        $expected = 20;

        $result = TaxesService::getVatPrice($price, 'invalid');

        $this->assertEquals($expected, $result);
    }

    public function test_get_price_with_vat(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->save();
        $price = 100;
        $vat = 'FR';
        $expected = 120;

        $result = TaxesService::getPriceWithVat($price, $vat);

        $this->assertEquals($expected, $result);
    }
    /**
     * @todo: fix this test when we have a fixed vat rate
     */
    // public function test_get_price_with_vat_fixed(): void
    // {
    //     $settings = app(SettingsService::class);
    //     $settings->set('store_vat_enabled', true);
    //     $settings->save();
    //     $expected = 30;

    //     putenv('STORE_FIXED_VAT_RATE=30');

    //     $result = TaxesService::getVatPercent();
    //     $this->assertEquals($expected, $result);
    // }

    public function test_get_price_with_vat_disabled(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', false);
        $settings->save();
        $expected = 0;

        $result = TaxesService::getVatPercent();

        $this->assertEquals($expected, $result);
    }

    public function test_company_country_rate_applies_to_a_paying_company(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);

        $this->assertSame('DE', TaxesService::resolveVatCountry($customer));
        $this->assertEquals(19, TaxesService::getVatPercent(null, $customer));
    }

    public function test_account_country_rate_applies_when_the_mode_is_by_country(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COUNTRY);

        $this->assertEquals(20, TaxesService::getVatPercent(null, $customer));
    }

    public function test_individual_ignores_company_country(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer->customer_type = Customer::TYPE_INDIVIDUAL;

        $this->assertEquals(20, TaxesService::getVatPercent(null, $customer));
    }

    public function test_company_without_company_country_falls_back_to_account_country(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer->company_country = null;

        $this->assertEquals(20, TaxesService::getVatPercent(null, $customer));
    }

    public function test_company_country_is_deduced_from_the_vat_number(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer->company_country = null;
        $customer->vat_number = 'DE123456789';
        $customer->vat_number_validated_at = now();

        $this->assertEquals(19, TaxesService::getVatPercent(null, $customer));
    }

    public function test_an_unconfirmed_vat_number_does_not_drive_the_rate(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer->company_country = null;
        $customer->vat_number = 'LU12345678';
        $customer->vat_number_validated_at = null;

        $this->assertSame('FR', TaxesService::resolveVatCountry($customer));
        $this->assertEquals(20, TaxesService::getVatPercent(null, $customer));
    }

    public function test_chosen_company_country_wins_over_the_vat_number(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer->company_country = 'BE';
        $customer->vat_number = 'DE123456789';

        $this->assertEquals(21, TaxesService::getVatPercent(null, $customer));
    }

    public function test_country_from_vat_number(): void
    {
        $this->assertSame('DE', TaxesService::countryFromVatNumber('de 123 456 789'));
        $this->assertSame('GR', TaxesService::countryFromVatNumber('EL123456789'));
        $this->assertSame('GB', TaxesService::countryFromVatNumber('XI123456789'));
        $this->assertNull(TaxesService::countryFromVatNumber('CHE-123.456.789'));
        $this->assertNull(TaxesService::countryFromVatNumber('123456789'));
        $this->assertNull(TaxesService::countryFromVatNumber(null));
    }

    public function test_customer_vat_metadata_wins_over_company_country(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer->save();
        $customer->attachMetadata(TaxesService::VAT_DISABLED_METADATA_KEY, 'true');

        $this->assertEquals(0, TaxesService::getVatPercent(null, $customer->fresh()));
    }

    public function test_invoice_recalculation_uses_its_customer_without_a_logged_in_user(): void
    {
        $customer = $this->companyCustomer(TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer->save();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id]);
        $invoice->items()->delete();
        $invoice->items()->create([
            'name' => 'Item', 'description' => 'Item', 'quantity' => 1, 'type' => 'custom_item', 'related_id' => 0, 'data' => [],
            'unit_price_ht' => 100, 'unit_price_ttc' => 119, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);

        $this->assertGuest();
        $invoice->unsetRelation('items');
        $invoice->recalculate();

        $this->assertEquals(19, $invoice->fresh()->tax);
    }

    private function companyCustomer(string $mode): Customer
    {
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', $mode);
        $settings->save();

        return Customer::factory()->make([
            'country' => 'FR',
            'customer_type' => Customer::TYPE_BUSINESS,
            'company_country' => 'DE',
        ]);
    }
}
