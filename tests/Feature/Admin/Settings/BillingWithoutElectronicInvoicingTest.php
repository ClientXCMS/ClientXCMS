<?php

namespace Tests\Feature\Admin\Settings;

use App\Http\Middleware\RequireAdminPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class BillingWithoutElectronicInvoicingTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private const SELLER = [
        'billing_legal_name' => 'Example', 'billing_siren' => '123456789', 'billing_operation_category' => 'services',
        'billing_address' => '1 rue de la Paix', 'billing_zipcode' => '75001', 'billing_city' => 'Paris', 'billing_country' => 'FR',
        'einvoicing_provider' => 'local', 'einvoicing_b2g_provider' => 'local', 'einvoicing_vat_regime' => 'real_normal_monthly', 'einvoicing_timezone' => 'Europe/Paris',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useOwnEnvironmentFile();
    }

    public function test_the_billing_page_is_saved_without_the_identity_that_electronic_invoicing_needs(): void
    {
        $this->save(array_map(fn () => null, self::SELLER))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('settings', ['name' => 'billing_invoice_prefix', 'value' => 'CTX']);
        $this->assertDatabaseMissing('settings', ['name' => 'billing_siren']);
    }

    public function test_electronic_invoicing_requires_the_identity_of_the_seller_and_its_provider(): void
    {
        $this->save(['einvoicing_enabled' => 'true'])->assertJsonValidationErrors(array_keys(self::SELLER));
        $this->save(['einvoicing_enabled' => 'true'] + self::SELLER)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('settings', ['name' => 'billing_siren', 'value' => '123456789']);
    }

    #[TestWith(['billing_siren', '1234'])]
    #[TestWith(['billing_country', 'ZZ'])]
    #[TestWith(['einvoicing_provider', 'unknown'])]
    public function test_a_field_that_is_filled_is_checked_without_electronic_invoicing(string $field, string $value): void
    {
        $this->save([$field => $value])->assertJsonValidationErrors($field);
    }

    private function save(array $data)
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('PUT', route('admin.settings.store.billing.save'), $data + [
            'store_currency' => 'EUR', 'app_address' => '1 rue de la Paix', 'billing_invoice_prefix' => 'CTX', 'billing_mode' => 'invoice', 'store_vat_rate' => 'vat_rate_by_country',
            'remove_pending_invoice' => 0, 'remove_pending_invoice_type' => 'cancel', 'display_product_price' => 'tax_excluded', 'minimum_days_to_force_renewal_with_upgrade' => 3,
        ]);
    }
}
