<?php

namespace Tests\Feature\Account;

use App\Helpers\Countries;
use App\Models\Account\Customer;
use App\Services\Core\LocaleService;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class FiscalProfileRateTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public static function rates(): array
    {
        return [
            'a listed country' => ['DE', '19'],
            'the rate of the countries out of the table' => ['CH', '7.7', ['store_vat_rate_unlisted' => '7.7']],
            'a rate that staff corrected' => ['DE', '18.5', ['store_vat_rate_corrections' => '[{"country":"DE","rate":18.5,"from":"2026-01-01","source":"Law"}]']],
            'the rate of the customer' => ['DE', '5.5', [], ['vat_percent' => '5.5']],
            'a customer without tax' => ['DE', '0', [], ['vat_disabled' => '1']],
            'the fixed rate of the store' => ['DE', '12.5', [], [], '12.5'],
            'a store without tax' => ['DE', '0', ['store_vat_enabled' => false]],
        ];
    }

    #[DataProvider('rates')]
    public function test_the_profile_shows_the_rate_that_the_invoice_applies(string $country, string $rate, array $settings = [], array $metadata = [], ?string $fixed = null): void
    {
        $customer = $this->customer(['customer_type' => Customer::TYPE_BUSINESS, 'company_country' => $country], $settings, $metadata);
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => $fixed]);

        $this->assertEquals(100 + (float) $rate, round(TaxesService::getPriceWithVat(100, null, $customer), 2));
        $this->assertShown($customer, $country, $rate);
    }

    public function test_the_profile_names_the_country_that_the_invoice_uses(): void
    {
        $customer = $this->customer(['customer_type' => Customer::TYPE_INDIVIDUAL, 'country' => 'BE', 'company_country' => 'DE']);

        $this->assertShown($customer, 'BE', '21');
    }

    private function customer(array $attributes, array $settings = [], array $metadata = []): Customer
    {
        $service = app(SettingsService::class);
        $service->set($settings + ['store_vat_enabled' => true, 'store_vat_rate' => TaxesService::VAT_RATE_BY_COMPANY_COUNTRY]);
        $service->save();
        $customer = Customer::factory()->create($attributes + ['country' => 'FR']);
        foreach ($metadata as $key => $value) {
            $customer->attachMetadata($key, $value);
        }

        return $customer->fresh();
    }

    private function assertShown(Customer $customer, string $country, string $rate): void
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->actingAs($customer, 'web')->get(route('front.profile.index'))->assertOk()->getContent());

        $line = $dom->getElementById('front-fiscal-company-country');
        $this->assertNotNull($line);
        $name = Countries::names()[$country] ?? $country;
        $this->assertSame(__('einvoicing.profile.vat_applied', ['country' => $name, 'rate' => $rate]), trim($line->textContent));
    }
}
