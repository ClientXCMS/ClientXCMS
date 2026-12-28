<?php

namespace Tests\Feature\Admin\Settings;

use App\Http\Controllers\Admin\Settings\SettingsBillingController;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Setting;
use App\Services\Core\LocaleService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class SettingsVatRatesTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private const LINE = ['country' => 'CH', 'rate' => '8.1', 'from' => '2024-01-01', 'source' => 'Federal tax administration'];

    private const EMPTY = ['country' => '', 'rate' => '', 'from' => '', 'source' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        Carbon::setTestNow('2026-12-24 12:00:00');
        $this->withSession([RequireAdminPassword::SESSION_KEY => time()]);
        $this->useOwnEnvironmentFile();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_the_lines_that_staff_enter_change_the_rates_and_an_emptied_line_is_removed(): void
    {
        $this->save([self::LINE, ['country' => 'de', 'rate' => '18.5', 'from' => '2026-12-24', 'source' => 'Law'], self::EMPTY])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals([8.1, 18.5], [TaxesService::getVatPercent('CH'), TaxesService::getVatPercent('DE')]);

        $this->save([self::EMPTY, 4 => self::LINE])->assertSessionHasNoErrors();
        $this->assertEquals([8.1, 19], [TaxesService::getVatPercent('CH'), TaxesService::getVatPercent('DE')]);

        $this->save([self::EMPTY])->assertSessionHasNoErrors();
        $this->assertEquals(20, TaxesService::getVatPercent('CH'));
        $this->assertDatabaseMissing('settings', ['name' => 'store_vat_rate_corrections']);
    }

    public function test_a_form_without_the_rates_keeps_them(): void
    {
        $this->save([self::LINE], ['store_vat_rate_unlisted' => '0'])->assertSessionHasNoErrors();
        $this->save(null)->assertSessionHasNoErrors();

        $this->assertEquals([8.1, 0], [TaxesService::getVatPercent('CH'), TaxesService::getVatPercent('US')]);
    }

    public function test_an_emptied_rate_outside_the_union_gives_back_the_one_of_a_store_of_the_union(): void
    {
        $this->save(null, ['store_vat_rate_unlisted' => '7.5', 'billing_vat_number' => 'BG123456789'])->assertSessionHasNoErrors();
        $this->assertEquals(7.5, TaxesService::getVatPercent('US'));

        $this->save(null, ['store_vat_rate_unlisted' => '', 'billing_vat_number' => 'BG123456789'])->assertSessionHasNoErrors();
        $this->assertEquals([0, 19], [TaxesService::getVatPercent('US'), TaxesService::getVatPercent('DE')]);
        $this->assertSame('', $this->page()->query('//input[@name="store_vat_rate_unlisted"]')->item(0)->getAttribute('value'));
    }

    public function test_a_line_that_is_incomplete_or_wrong_is_refused(): void
    {
        $wrong = [
            'country' => ['', 'ZZ', 'CHE', ['CH']],
            'rate' => ['', '-1', '100.01', '8.123', 'abc'],
            'from' => ['', '2024-13-01', '01/01/2024', 'tomorrow'],
            'source' => ['', str_repeat('a', 256)],
        ];
        foreach ($wrong as $field => $values) {
            foreach ($values as $value) {
                $this->save([self::EMPTY, [$field => $value] + self::LINE])->assertJsonValidationErrors('store_vat_rate_corrections.1.'.$field);
            }
        }
        $this->save(array_fill(0, 51, self::LINE))->assertJsonValidationErrors('store_vat_rate_corrections');
        $this->save('text')->assertJsonValidationErrors('store_vat_rate_corrections');
        foreach (['-1', '101', 'abc'] as $rate) {
            $this->save(null, ['store_vat_rate_unlisted' => $rate])->assertJsonValidationErrors('store_vat_rate_unlisted');
        }

        $this->assertEquals([20, 20], [TaxesService::getVatPercent('CH'), TaxesService::getVatPercent('US')]);
    }

    public function test_only_staff_who_manage_the_settings_change_the_rates(): void
    {
        $this->save([self::LINE], ['store_vat_rate_unlisted' => '0'], ['admin.show_invoices'])->assertForbidden();

        $this->assertEquals([20, 20], [TaxesService::getVatPercent('CH'), TaxesService::getVatPercent('US')]);
    }

    public function test_the_page_shows_each_rate_with_its_date_and_its_source(): void
    {
        Setting::updateSettings(['store_vat_rate_corrections' => json_encode([['country' => 'CH', 'rate' => 8.1, 'from' => '2024-01-01', 'source' => '<b>Law</b>']]), 'store_vat_rate_unlisted' => '0']);

        $page = $this->page();
        $rows = $page->query('//table[@id="vat_rates"]/tbody/tr');
        $texts = [];
        foreach ($rows as $row) {
            $texts[] = trim(preg_replace('/\s+/', ' ', $row->textContent));
        }
        $this->assertCount(count(TaxesService::arrayVatPercents()), $texts);
        $this->assertNotEmpty(preg_grep('/\(RE\) 8[.,]5 % 01\/01\/2014/', $texts));
        $this->assertNotEmpty(preg_grep('/^.*\(FI\) 25[.,]5 % 01\/09\/2024/', $texts));
        $this->assertNotEmpty(preg_grep('/\(CH\) 8[.,]1 % 01\/01\/2024 <b>Law<\/b>$/', $texts));
        $this->assertSame('0', $page->query('//input[@name="store_vat_rate_unlisted"]')->item(0)->getAttribute('value'));
        $this->assertSame(['CH', '', '', ''], array_map(fn ($input) => $input->getAttribute('value'), iterator_to_array($page->query('//input[contains(@name, "[country]")]'))));
        foreach ($page->query('//input[starts-with(@name, "store_vat_rate_corrections")]') as $input) {
            $this->assertNotSame('', trim($input->getAttribute('aria-label')), $input->getAttribute('name'));
        }
    }

    public function test_a_refused_form_shows_what_was_typed_and_why(): void
    {
        $this->page();
        $url = route('admin.settings.show', ['card' => 'billing', 'uuid' => 'billing']);
        $this->from($url)->put(route('admin.settings.store.billing.save'), ['store_vat_rate_corrections' => [self::EMPTY, ['rate' => '101'] + self::LINE]])->assertRedirect($url);

        $page = $this->page();
        $input = $page->query('//input[@name="store_vat_rate_corrections[1][rate]"]')->item(0);
        $this->assertSame(['101', 'true'], [$input->getAttribute('value'), $input->getAttribute('aria-invalid')]);
        $this->assertStringContainsString('100', $page->query('//*[@id="'.$input->getAttribute('aria-describedby').'"]')->item(0)->textContent);
    }

    private function page(): \DOMXPath
    {
        if (app('settings')->getCurrentItem('billing', 'billing') === null) {
            app('settings')->addCard('billing', 'billing.admin.title', 'billing.admin.subheading', 4);
            app('settings')->addCardItem('billing', 'billing', 'billing.admin.settings.title', 'billing.admin.settings.description', 'bi bi-basket2-fill', [SettingsBillingController::class, 'showBilling'], 'admin.manage_settings');
        }
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->performAdminAction('GET', route('admin.settings.show', ['card' => 'billing', 'uuid' => 'billing']), [], ['admin.manage_settings'])->assertOk()->getContent());

        return new \DOMXPath($dom);
    }

    private function save(mixed $lines, array $data = [], array $permissions = ['*']): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.settings.store.billing.save'), ($lines === null ? [] : ['store_vat_rate_corrections' => $lines]) + $data + [
            'store_vat_enabled' => 'true', 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_currency' => 'EUR', 'app_address' => '1 rue de la Paix', 'billing_invoice_prefix' => 'CTX', 'billing_mode' => 'invoice',
            'remove_pending_invoice' => 0, 'remove_pending_invoice_type' => 'cancel', 'display_product_price' => 'tax_excluded',
            'minimum_days_to_force_renewal_with_upgrade' => 3, 'billing_legal_name' => 'Example', 'billing_siren' => '123456789',
            'billing_operation_category' => 'services', 'billing_address' => '1 rue de la Paix', 'billing_zipcode' => '75001', 'billing_city' => 'Paris',
            'billing_country' => 'FR', 'einvoicing_provider' => 'local', 'einvoicing_b2g_provider' => 'local', 'einvoicing_vat_regime' => 'real_normal_monthly',
            'einvoicing_timezone' => 'Europe/Paris',
        ], $permissions);
    }
}
