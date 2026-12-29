<?php

namespace Tests\Feature\Admin\Settings;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class SettingsInvoicePrefixTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useOwnEnvironmentFile();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        Setting::updateSettings(['billing_invoice_prefix' => 'CTX', 'billing_mode' => 'invoice']);
        Customer::factory()->create();
    }

    public function test_a_new_prefix_applies_to_the_next_invoices_only(): void
    {
        $paid = Invoice::factory()->create(['invoice_number' => 'CTX-2026-11-0001', 'status' => Invoice::STATUS_PAID]);
        $issued = Invoice::factory()->create(['invoice_number' => 'CTX-2026-11-0002', 'status' => Invoice::STATUS_PENDING]);
        $issued->forceFill(['issued_at' => now()])->saveQuietly();
        $pending = Invoice::factory()->create(['invoice_number' => 'CTX-PROFORMA-2026-11-0001', 'status' => Invoice::STATUS_PENDING]);

        $this->save(['billing_invoice_prefix' => 'NEW', 'app_address' => '2 rue du Test'])->assertSessionHasNoErrors()->assertSessionHas('success');
        Invoice::updateInvoicePrefix('NEW');

        $this->assertSame(['CTX-2026-11-0001', 'CTX-2026-11-0002', 'CTX-PROFORMA-2026-11-0001'], Invoice::whereKey([$paid->id, $issued->id, $pending->id])->orderBy('id')->pluck('invoice_number')->all());
        $this->assertDatabaseHas('settings', ['name' => 'billing_invoice_prefix', 'value' => 'NEW']);
        $this->assertDatabaseHas('settings', ['name' => 'app_address', 'value' => '2 rue du Test']);
        $this->assertSame('NEW-2026-11-0001', Invoice::generateInvoiceNumber('2026-11'));
    }

    public function test_a_prefix_used_again_goes_on_with_its_numbers(): void
    {
        $this->assertSame('CTX-2026-11-0001', Invoice::generateInvoiceNumber('2026-11'));
        $this->save(['billing_invoice_prefix' => 'NEW'])->assertSessionHasNoErrors();
        $this->assertSame('NEW-2026-11-0001', Invoice::generateInvoiceNumber('2026-11'));
        $this->save(['billing_invoice_prefix' => 'CTX'])->assertSessionHasNoErrors();

        $this->assertSame('CTX-2026-11-0002', Invoice::generateInvoiceNumber('2026-11'));
    }

    private function save(array $data): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.settings.store.billing.save'), $data + [
            'store_currency' => 'EUR', 'app_address' => '1 rue du Test', 'billing_mode' => 'invoice', 'store_vat_rate' => 'vat_rate_by_country',
            'remove_pending_invoice' => 0, 'remove_pending_invoice_type' => 'cancel', 'display_product_price' => 'tax_excluded',
            'minimum_days_to_force_renewal_with_upgrade' => 3,
        ]);
    }
}
