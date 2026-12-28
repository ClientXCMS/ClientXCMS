<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Services\Billing\InvoiceService;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class OverseasDepartmentTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => 21, 'STORE_VAT_COUNTRY' => null]);
        $this->store('FR32123456789', 'FR');
    }

    /** A store below the threshold of distance sales has a fixed rate: its customers overseas paid the one of mainland France. */
    #[DataProvider('customersOfAFixedRate')]
    public function test_a_fixed_rate_leaves_each_overseas_department_its_own(string $country, float $company, float $online, float $human): void
    {
        $this->assertEquals([$company, $online, $human], [
            $this->rate($country, Customer::TYPE_BUSINESS), $this->rate($country), $this->rate($country, nature: ServiceNature::Human),
        ]);
    }

    public static function customersOfAFixedRate(): array
    {
        return [
            'Guadeloupe' => ['GP', 8.5, 8.5, 21],
            'Martinique' => ['MQ', 8.5, 8.5, 21],
            'Réunion' => ['RE', 8.5, 8.5, 21],
            'French Guiana' => ['GF', 0, 0, 21],
            'Mayotte' => ['YT', 0, 0, 21],
            'mainland France' => ['FR', 21, 21, 21],
            'Monaco' => ['MC', 21, 21, 21],
            'another member state' => ['DE', 21, 21, 21],
        ];
    }

    public function test_a_store_of_a_department_keeps_its_fixed_rate_at_home(): void
    {
        $this->store('FR32123456789', 'RE');

        $this->assertEquals([21, 21, 8.5], [$this->rate('RE'), $this->rate('RE', nature: ServiceNature::Human), $this->rate('GP')]);
    }

    public function test_a_store_without_the_number_of_a_member_state_keeps_its_fixed_rate_everywhere(): void
    {
        $this->store(null, 'FR');

        $this->assertEquals([21, 21], [$this->rate('GP'), $this->rate('GF')]);
    }

    /** The company declares the tax in France: charging it too makes it pay twice. */
    #[DataProvider('companiesOfAStoreOfAnotherMemberState')]
    public function test_a_store_of_another_member_state_leaves_the_tax_to_the_company(string $country, bool $confirmed, float $rate, string $category, string $seller = 'BG'): void
    {
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null]);
        $this->store($seller.'32123456789', $seller);
        $product = $this->createProductModel('active', 1, ['monthly' => 100]);

        $invoice = InvoiceService::createInvoiceFromProduct($this->customer($country, Customer::TYPE_BUSINESS, $confirmed), $product, 'monthly', 'USD')->fresh();

        $this->assertEquals([$rate, 100 + $rate, $category], [$invoice->tax, $invoice->total, $invoice->items->sole()->tax_category]);
    }

    public static function companiesOfAStoreOfAnotherMemberState(): array
    {
        return [
            'Guadeloupe' => ['GP', true, 0, 'reverse_charge'],
            'Martinique' => ['MQ', true, 0, 'reverse_charge'],
            'Réunion' => ['RE', true, 0, 'reverse_charge'],
            'Monaco' => ['MC', true, 0, 'reverse_charge'],
            'number not confirmed' => ['RE', false, 8.5, 'standard'],
            'department without VAT' => ['GF', true, 0, 'zero'],
            'French store' => ['RE', true, 8.5, 'standard', 'FR'],
        ];
    }

    /** A French number says nothing of the department: these companies paid the rate of mainland France. */
    #[DataProvider('companiesOfAStoreTaxingByCompanyCountry')]
    public function test_the_address_overseas_comes_before_the_france_of_the_company(string $country, bool $confirmed, string $companyCountry, float $rate, ?string $seller = 'FR32123456789'): void
    {
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null]);
        $this->store($seller, 'FR');
        Setting::updateSettings(['store_vat_rate' => TaxesService::VAT_RATE_BY_COMPANY_COUNTRY]);
        $customer = $this->customer($country, Customer::TYPE_BUSINESS, $confirmed);
        $customer->forceFill(['company_country' => $companyCountry])->save();

        $this->assertEquals($rate, TaxesService::getVatPercent(null, $customer->fresh()));
    }

    public static function companiesOfAStoreTaxingByCompanyCountry(): array
    {
        return [
            'confirmed number' => ['RE', true, 'FR', 8.5],
            'department without VAT' => ['GF', true, 'FR', 0],
            'France typed by the team' => ['RE', false, 'FR', 8.5],
            'other country typed by the team' => ['RE', false, 'DE', 19],
            'mainland company' => ['FR', true, 'FR', 20],
            'store without a number' => ['RE', true, 'FR', 20, null],
        ];
    }

    #[DataProvider('rulesThatComeFirst')]
    public function test_the_rate_of_the_department_comes_after_the_choices_of_the_store(array $metadata, array $settings, float $rate, bool $confirmed = false): void
    {
        Setting::updateSettings($settings);
        $customer = $this->customer('RE', Customer::TYPE_BUSINESS, $confirmed);
        foreach ($metadata as $key => $value) {
            $customer->attachMetadata($key, $value);
        }

        $this->assertEquals($rate, TaxesService::getVatPercent(null, $customer->fresh()));
    }

    public static function rulesThatComeFirst(): array
    {
        return [
            'own rate of the customer' => [[TaxesService::VAT_PERCENT_METADATA_KEY => '5.5'], [], 5.5],
            'exempt customer' => [[TaxesService::VAT_DISABLED_METADATA_KEY => 'true'], [], 0],
            'rate corrected in the settings' => [[], ['store_vat_rate_corrections' => '[{"country":"RE","rate":9,"from":"2020-01-01","source":"Law"}]'], 9],
            'reverse charge' => [[], ['billing_vat_number' => 'BG32123456789', 'billing_country' => 'BG'], 0, true],
        ];
    }

    private function store(?string $number, string $country): void
    {
        Setting::updateSettings([
            'store_vat_enabled' => 'true', 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'billing_mode' => 'proforma', 'billing_operation_category' => 'services', 'billing_vat_number' => $number, 'billing_country' => $country,
        ]);
    }

    private function customer(string $country, string $type, bool $confirmed = false): Customer
    {
        $customer = Customer::factory()->create();
        $customer->forceFill([
            'country' => $country, 'customer_type' => $type, 'vat_number' => $confirmed ? 'FR40303265045' : null,
            'vat_number_validated_at' => $confirmed ? now() : null, 'company_country' => $confirmed ? 'FR' : null,
        ])->save();

        return $customer->fresh();
    }

    private function rate(string $country, string $type = Customer::TYPE_INDIVIDUAL, ServiceNature $nature = ServiceNature::Online): float
    {
        return (float) TaxesService::getVatPercent(null, $this->customer($country, $type), $nature);
    }
}
