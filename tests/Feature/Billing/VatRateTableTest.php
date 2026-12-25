<?php

namespace Tests\Feature\Billing;

use App\Helpers\Countries;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Services\Billing\InvoiceService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class VatRateTableTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    /** Standard rates answered by the TEDB service of the European Commission for 2026-12-24, by gov.uk for GB, by the French tax code for GF, GP, MQ, RE and YT. */
    private const OFFICIAL = [
        'AT' => 20, 'BE' => 21, 'BG' => 20, 'CY' => 19, 'CZ' => 21, 'DE' => 19, 'DK' => 25, 'EE' => 24, 'ES' => 21, 'FI' => 25.5,
        'FR' => 20, 'GB' => 20, 'GF' => 0, 'GP' => 8.5, 'GR' => 24, 'HR' => 25, 'HU' => 27, 'IE' => 23, 'IT' => 22, 'LT' => 21, 'LU' => 17, 'LV' => 21, 'MC' => 20,
        'MQ' => 8.5, 'MT' => 18, 'NL' => 21, 'PL' => 23, 'PT' => 23, 'RE' => 8.5, 'RO' => 21, 'SE' => 25, 'SI' => 22, 'SK' => 23, 'YT' => 0,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 12:00:00');
        Setting::updateSettings(['store_vat_enabled' => 'true', 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED]);
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_the_delivered_rates_are_the_official_ones(): void
    {
        $rates = TaxesService::arrayVatPercents();
        ksort($rates);

        $this->assertEquals(self::OFFICIAL, $rates);
    }

    public function test_each_delivered_rate_has_a_date_and_a_source(): void
    {
        $lines = json_decode(file_get_contents(resource_path('vat_rates.json')), true, flags: JSON_THROW_ON_ERROR)['rates'];

        $this->assertSame(array_keys(self::OFFICIAL), array_values(array_unique(array_column($lines, 'country'))));
        foreach ($lines as $line) {
            $this->assertArrayHasKey($line['country'], Countries::allNames());
            $this->assertSame($line['from'], Carbon::createFromFormat('!Y-m-d', $line['from'])->toDateString());
            $this->assertStringStartsWith('https://', $line['source']);
        }
    }

    public function test_the_other_french_territories_follow_the_rate_of_the_countries_out_of_the_table(): void
    {
        Setting::updateSettings(['store_vat_rate_unlisted' => '7.7']);

        $this->assertEquals(array_fill(0, 7, 7.7), $this->rates('MF', 'BL', 'PM', 'WF', 'PF', 'NC', 'TF'));
    }

    public function test_a_store_keeps_its_own_rate_for_a_french_territory_until_it_removes_its_correction(): void
    {
        $this->correct(['country' => 'RE', 'rate' => 20, 'from' => '2026-12-24']);
        $customer = Customer::factory()->create(['country' => 'RE']);
        $corrected = InvoiceService::createInvoiceFromService($this->createServiceModel($customer->id, 'active', ['monthly' => 100]));
        $stored = $this->stored($corrected);
        Carbon::setTestNow('2027-01-02 12:00:00');
        $this->assertEquals([20, 8.5], $this->rates('RE', 'MQ'));

        Setting::updateSettings(['store_vat_rate_corrections' => null]);
        $delivered = InvoiceService::createInvoiceFromService($this->createServiceModel($customer->id, 'active', ['monthly' => 100]));

        $this->assertSame([100.0, 20.0, 120.0, 120.0, 20.0], $this->amounts($corrected));
        $this->assertSame([100.0, 8.5, 108.5, 108.5, 8.5], $this->amounts($delivered));
        $this->assertSame($stored, $this->stored($corrected));
    }

    public function test_an_invoice_for_a_territory_without_vat_has_no_tax(): void
    {
        foreach (['GF', 'YT'] as $country) {
            $invoice = InvoiceService::createInvoiceFromService($this->createServiceModel(Customer::factory()->create(['country' => $country])->id, 'active', ['monthly' => 100]));

            $this->assertSame([100.0, 0.0, 100.0, 100.0, 0.0], $this->amounts($invoice), $country);
        }
    }

    public function test_a_correction_applies_from_its_date(): void
    {
        $this->correct(['country' => 'FI', 'rate' => 26, 'from' => '2027-01-01'], ['country' => 'CH', 'rate' => 8.1, 'from' => '2024-01-01'], ['country' => 'GB', 'rate' => 0, 'from' => '2026-12-24']);

        $this->assertEquals([25.5, 8.1, 0], $this->rates('FI', 'CH', 'GB'));
        $this->assertEquals(8.1, TaxesService::arrayVatPercents()['CH']);
        Carbon::setTestNow('2026-12-31 23:59:59');
        $this->assertEquals(25.5, TaxesService::getVatPercent('FI'));
        Carbon::setTestNow('2027-01-01 00:00:00');
        $this->assertEquals([26, 8.1, 0], $this->rates('FI', 'CH', 'GB'));
    }

    public function test_the_latest_rate_in_force_wins_whatever_the_order_of_the_lines(): void
    {
        $this->correct(['country' => 'DE', 'rate' => 18, 'from' => '2026-06-01'], ['country' => 'DE', 'rate' => 17, 'from' => '2026-01-01'], ['country' => 'EE', 'rate' => 22, 'from' => '2024-01-01'], ['country' => 'FR', 'rate' => 19, 'from' => '2014-01-01']);

        $this->assertEquals([18, 24, 19], $this->rates('DE', 'EE', 'FR'));
    }

    public function test_the_rate_of_a_country_that_is_not_listed_is_the_one_of_the_setting(): void
    {
        $this->assertEquals([20, 20], $this->rates('US', 'CH'));

        foreach (['0' => 0, '7.7' => 7.7] as $saved => $rate) {
            Setting::updateSettings(['store_vat_rate_unlisted' => (string) $saved]);
            $this->assertEquals([$rate, $rate, 19], $this->rates('US', 'CH', 'DE'));
        }
    }

    public function test_settings_that_cannot_be_read_leave_the_delivered_rates(): void
    {
        foreach (['not json', '"text"', '12', '[{"country":"DE"}]', '[1]'] as $value) {
            Setting::updateSettings(['store_vat_rate_corrections' => $value]);
            $this->assertEquals(19, TaxesService::getVatPercent('DE'), $value);
        }
    }

    public function test_a_renewal_follows_the_rate_of_its_day_and_the_earlier_invoices_keep_their_amounts(): void
    {
        $this->correct(['country' => 'FI', 'rate' => 27, 'from' => '2027-01-01']);
        $customer = Customer::factory()->create(['country' => 'FI']);
        $before = InvoiceService::createInvoiceFromService($this->createServiceModel($customer->id, 'active', ['monthly' => 100]));
        $issued = InvoiceService::createInvoiceFromService($this->createServiceModel($customer->id, 'active', ['monthly' => 100]));
        $issued->forceFill(['status' => Invoice::STATUS_PAID, 'paid_at' => now(), 'issued_at' => now()])->saveQuietly();
        $this->assertSame([100.0, 25.5, 125.5, 125.5, 25.5], $this->amounts($before));
        $stored = [$this->stored($before), $this->stored($issued)];

        Carbon::setTestNow('2027-01-02 12:00:00');
        $after = InvoiceService::createInvoiceFromService($this->createServiceModel($customer->id, 'active', ['monthly' => 100]));
        foreach ([$before, $issued] as $invoice) {
            try {
                Invoice::find($invoice->id)->recalculate();
            } catch (\LogicException) {
            }
        }

        $this->assertSame([100.0, 27.0, 127.0, 127.0, 27.0], $this->amounts($after));
        $this->assertSame($stored, [$this->stored($before), $this->stored($issued)]);
        $this->assertSame(3, DB::table('invoices')->count());
    }

    public function test_a_line_without_a_stored_rate_keeps_the_rate_of_its_amounts(): void
    {
        $invoice = InvoiceService::createInvoiceFromService($this->createServiceModel(Customer::factory()->create(['country' => 'FI'])->id, 'active', ['monthly' => 100]));
        DB::table('invoice_items')->where('invoice_id', $invoice->id)->update(['unit_price_ttc' => 124, 'vat_rate' => null]);

        $this->assertSame([24.0], array_values(Invoice::find($invoice->id)->lineTaxes()));

        DB::table('invoice_items')->where('invoice_id', $invoice->id)->update(['unit_price_ttc' => 0]);
        $this->assertSame([25.5], array_values(Invoice::find($invoice->id)->lineTaxes()));
    }

    private function correct(array ...$lines): void
    {
        Setting::updateSettings(['store_vat_rate_corrections' => json_encode(array_map(fn (array $line) => $line + ['source' => 'Official journal'], $lines))]);
    }

    private function rates(string ...$countries): array
    {
        return array_map(fn (string $iso) => TaxesService::getVatPercent($iso), $countries);
    }

    private function amounts(Invoice $invoice): array
    {
        $invoice = Invoice::with('items')->findOrFail($invoice->id);
        $item = $invoice->items->sole();

        return array_map('floatval', [$invoice->subtotal, $invoice->tax, $invoice->total, $item->unit_price_ttc, $item->vat_rate]);
    }

    private function stored(Invoice $invoice): array
    {
        return [
            (array) DB::table('invoices')->where('id', $invoice->id)->select(['subtotal', 'tax', 'total', 'setupfees', 'invoice_number'])->first(),
            DB::table('invoice_items')->where('invoice_id', $invoice->id)->get(['unit_price_ht', 'unit_price_ttc', 'unit_setup_ht', 'unit_setup_ttc', 'vat_rate'])->map(fn ($item) => (array) $item)->all(),
        ];
    }
}
