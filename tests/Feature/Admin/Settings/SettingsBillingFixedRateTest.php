<?php

namespace Tests\Feature\Admin\Settings;

use App\Core\Environment\RuntimeEnvironment;
use App\Http\Controllers\Admin\Settings\SettingsBillingController;
use App\Http\Middleware\RequireAdminPassword;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsBillingFixedRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession([RequireAdminPassword::SESSION_KEY => time()]);
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_the_fixed_rate_is_the_one_that_staff_enter(): void
    {
        $this->save(['store_vat_rate' => TaxesService::VAT_RATE_FIXED, 'store_fixed_vat_rate' => '8.5'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('settings', ['name' => 'env_store_fixed_vat_rate', 'value' => '8.5']);
        $this->assertDatabaseMissing('settings', ['name' => 'store_fixed_vat_rate']);
        $this->assertEquals(8.5, TaxesService::getVatPercent());
    }

    public function test_a_store_that_leaves_the_fixed_rate_goes_back_to_the_country_rates(): void
    {
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => 8.5]);

        $this->save(['store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_fixed_vat_rate' => '8.5'])->assertSessionHasNoErrors();

        $this->assertEquals(20, TaxesService::getVatPercent());
    }

    public function test_the_fixed_mode_requires_a_rate_between_zero_and_a_hundred(): void
    {
        foreach ([null, '0', '-5', '101', '8.555', 'abc'] as $rate) {
            $this->save(['store_vat_rate' => TaxesService::VAT_RATE_FIXED, 'store_fixed_vat_rate' => $rate])->assertJsonValidationErrors('store_fixed_vat_rate');
        }
        $this->assertEquals(20, TaxesService::getVatPercent());
    }

    public function test_the_settings_page_shows_the_fixed_rate_and_the_order_of_the_rules(): void
    {
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => 8.5]);
        // BillingServiceProvider declares no card while testing.
        app('settings')->addCard('billing', 'billing.admin.title', 'billing.admin.subheading', 4);
        app('settings')->addCardItem('billing', 'billing', 'billing.admin.settings.title', 'billing.admin.settings.description', 'bi bi-basket2-fill', [SettingsBillingController::class, 'showBilling'], 'admin.manage_settings');

        $page = $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'billing', 'uuid' => 'billing']));

        $page->assertOk()->assertSee(__('billing.admin.settings.fields.rates.help'))->assertSee('aria-describedby="store_vat_rate_help"', false);
        $this->assertMatchesRegularExpression('/<input type="number"[^>]*value="8\.5" name="store_fixed_vat_rate"/', $page->getContent());
    }

    private function save(array $data)
    {
        return $this->performAdminAction('PUT', route('admin.settings.store.billing.save'), $data + [
            'store_vat_enabled' => 'true', 'store_currency' => 'EUR', 'app_address' => '1 rue de la Paix', 'billing_invoice_prefix' => 'CTX', 'billing_mode' => 'invoice',
            'remove_pending_invoice' => 0, 'remove_pending_invoice_type' => 'cancel', 'display_product_price' => 'tax_excluded',
            'minimum_days_to_force_renewal_with_upgrade' => 3, 'billing_legal_name' => 'Example', 'billing_siren' => '123456789',
            'billing_operation_category' => 'services', 'billing_address' => '1 rue de la Paix', 'billing_zipcode' => '75001', 'billing_city' => 'Paris',
            'billing_country' => 'FR', 'einvoicing_provider' => 'local', 'einvoicing_b2g_provider' => 'local', 'einvoicing_vat_regime' => 'real_normal_monthly',
            'einvoicing_timezone' => 'Europe/Paris',
        ]);
    }
}
