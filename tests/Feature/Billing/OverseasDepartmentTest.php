<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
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

    private function store(?string $number, string $country): void
    {
        Setting::updateSettings([
            'store_vat_enabled' => 'true', 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'billing_mode' => 'proforma', 'billing_operation_category' => 'services', 'billing_vat_number' => $number, 'billing_country' => $country,
        ]);
    }

    private function customer(string $country, string $type): Customer
    {
        $customer = Customer::factory()->create();
        $customer->forceFill(['country' => $country, 'customer_type' => $type])->save();

        return $customer->fresh();
    }

    private function rate(string $country, string $type = Customer::TYPE_INDIVIDUAL, ServiceNature $nature = ServiceNature::Online): float
    {
        return (float) TaxesService::getVatPercent(null, $this->customer($country, $type), $nature);
    }
}
