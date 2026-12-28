<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

class InvoiceLineNatureTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        Setting::updateSettings([
            'store_vat_enabled' => 'true', 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED,
            'billing_mode' => 'proforma', 'billing_operation_category' => 'services', 'billing_vat_number' => 'BG123456789', 'billing_country' => 'BG',
        ]);
        $this->createGatewayModel();
        $customer = Customer::factory()->create(['country' => 'US', 'customer_type' => Customer::TYPE_INDIVIDUAL]);
        $this->invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_DRAFT, 'currency' => 'USD', 'subtotal' => 0, 'tax' => 0, 'total' => 0]);
    }

    /** The team types the price paid; the tax inside it depends on what is sold. */
    #[TestWith([null, 120.0, 0.0])]
    #[TestWith(['online', 120.0, 0.0])]
    #[TestWith(['human', 100.0, 20.0])]
    public function test_a_free_line_is_taxed_by_its_nature(?string $nature, float $net, float $tax): void
    {
        $this->add(['related' => 'custom_item', 'related_id' => 0], $nature)->assertSessionHas('success');

        $this->assertTotals($net, $tax);
    }

    /** The product fills the choice in, the team has the last word. */
    #[TestWith([null, 100.0, 20.0])]
    #[TestWith(['human', 100.0, 20.0])]
    #[TestWith(['online', 120.0, 0.0])]
    public function test_a_product_line_starts_from_the_nature_of_the_product(?string $nature, float $net, float $tax): void
    {
        $product = $this->createProductModel('active', 5, ['monthly' => 100]);
        $product->setServiceNature(ServiceNature::Human);

        $this->add(['related' => 'product', 'related_id' => $product->id, 'billing' => 'monthly'], $nature)->assertSessionHas('success');

        $this->assertTotals($net, $tax);
    }

    public function test_the_renewal_of_a_service_takes_the_nature_chosen(): void
    {
        $service = $this->createServiceModel($this->invoice->customer_id, 'active', ['monthly' => 100]);

        $this->add(['related' => 'service', 'related_id' => $service->id], 'human')->assertSessionHas('success');

        $this->assertTotals(100, 20);
    }

    /** The price that the store enters stays, with a discount and an option that follow. */
    #[TestWith([TaxesService::MODE_TAX_EXCLUDED, 99.0, 19.8])]
    #[TestWith([TaxesService::MODE_TAX_INCLUDED, 82.5, 16.5])]
    public function test_changing_the_nature_of_a_line_recalculates_the_draft(string $mode, float $net, float $tax): void
    {
        Setting::updateSettings(['store_mode_tax' => $mode]);
        $coupon = $this->createCouponModel('percent', ['monthly' => 10]);
        $coupon->update(['applied_month' => -1]);
        $line = $this->line();
        $option = $this->line(['parent_id' => $line->id, 'type' => 'config_option', 'unit_price_ht' => 9, 'unit_price_ttc' => 9]);
        $this->invoice->unsetRelation('items')->recalculate();
        $this->assertTotals(109, 0);

        $this->change($line, ['service_nature' => 'human', 'coupon_id' => $coupon->id])->assertSessionHas('success');

        $this->assertTotals($net, $tax);
        $this->assertSame([ServiceNature::Human, 'standard', null], [$option->refresh()->serviceNature(), $option->tax_category, $option->tax_exemption_reason]);
        $this->assertEquals([20, 20], [$line->refresh()->vat_rate, $option->vat_rate]);

        $this->change($line, ['service_nature' => 'online'])->assertSessionHas('success');

        $this->assertSame(['out_of_scope', 'out_of_scope'], [$line->refresh()->tax_category, $option->refresh()->tax_category]);
        $this->assertEquals(0, $this->invoice->refresh()->tax);
    }

    /** An option discounted on its own would keep the reduction of its former amount. */
    public function test_the_discount_of_an_option_follows_the_nature_of_its_line(): void
    {
        Setting::updateSettings(['store_mode_tax' => TaxesService::MODE_TAX_INCLUDED]);
        $coupon = $this->createCouponModel('percent', ['monthly' => 10]);
        $coupon->update(['applied_month' => -1]);
        $line = $this->line();
        $this->line(['parent_id' => $line->id, 'type' => 'config_option', 'unit_price_ht' => 120, 'unit_price_ttc' => 120, 'discount' => $coupon->discountArray(120, 0, 'monthly')]);

        $this->change($line, ['service_nature' => 'human'])->assertSessionHas('success');

        $this->assertTotals(173.33, 34.67);
    }

    public function test_saving_a_line_without_the_choice_keeps_its_nature(): void
    {
        $line = $this->line(['data' => ['service_nature' => 'human'], 'unit_price_ttc' => 120]);

        $this->change($line, ['name' => 'Renamed'])->assertSessionHas('success');

        $this->assertSame(['Renamed', ServiceNature::Human], [$line->refresh()->name, $line->serviceNature()]);
        $this->assertTotals(100, 20);
    }

    public function test_an_unknown_nature_is_refused(): void
    {
        $this->add(['related' => 'custom_item', 'related_id' => 0], 'goods')->assertJsonValidationErrors('service_nature');
        $this->change($this->line(), ['service_nature' => 'goods'])->assertJsonValidationErrors('service_nature');
    }

    public function test_an_issued_invoice_keeps_the_nature_of_its_lines(): void
    {
        $line = $this->line();
        $this->invoice->update(['status' => Invoice::STATUS_PENDING, 'issued_at' => now()]);
        Setting::updateSettings(['billing_mode' => 'invoice']);

        $this->change($line, ['service_nature' => 'human'])->assertSessionHas('error');
        $this->add(['related' => 'custom_item', 'related_id' => 0], 'human')->assertSessionHas('error');

        $this->assertSame(1, $this->invoice->items()->count());
        $this->assertSame(ServiceNature::Online, $line->refresh()->serviceNature());
        $this->assertTrue($this->invoice->refresh()->isElectronicallyLocked());
        $this->expectException(\LogicException::class);
        $line->changeNature(ServiceNature::Human)->save();
    }

    public function test_staff_without_the_permission_cannot_choose_a_nature(): void
    {
        $line = $this->line();
        $permissions = ['admin.manage_products'];

        $this->performAdminAction('PATCH', $this->lineUrl($line), $this->fields(['service_nature' => 'human']), $permissions)->assertForbidden();
        $this->performAdminAction('POST', route('admin.invoices.draft', $this->invoice), $this->fields(['related' => 'custom_item', 'related_id' => 0, 'service_nature' => 'human']), $permissions)->assertForbidden();

        $this->assertSame(ServiceNature::Online, $line->refresh()->serviceNature());
    }

    /** The script of the draft writes the price of the nature chosen: it is worked out here, for the customer of the invoice. */
    public function test_the_forms_offer_the_nature_and_the_price_of_each(): void
    {
        $product = $this->createProductModel('active', 5, ['monthly' => 100]);
        $product->setServiceNature(ServiceNature::Human);
        $line = $this->line(['related_id' => $product->id, 'type' => 'service', 'data' => ['service_nature' => 'human'], 'unit_price_ttc' => 120]);

        $forms = [
            $this->performAdminAction('GET', route('admin.invoices.config', $this->invoice).'?related=product&related_id='.$product->id)->assertOk()->getContent() => 'service_nature',
            $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice))->assertOk()->getContent() => 'service_nature_'.$line->id,
        ];

        foreach ($forms as $html => $id) {
            $page = new \DOMDocument;
            @$page->loadHTML('<?xml encoding="utf-8">'.$html);
            $xpath = new \DOMXPath($page);
            $this->assertSame(1, $xpath->query("//label[@for='$id']")->length);
            $select = $xpath->query("//select[@id='$id' and @name='service_nature']")->item(0);
            $this->assertSame('human', $xpath->query('option[@selected]', $select)->item(0)->getAttribute('value'));
            $this->assertSame(__('billing.service_nature.help'), $xpath->query("//label[@for='$id']/following-sibling::span/button")->item(0)->getAttribute('aria-label'));
            $radio = $xpath->query("//input[@type='radio' and @name='billing']")->item(0);
            $this->assertEquals([100, 120], array_map(fn (string $nature) => json_decode($radio->getAttribute("data-pricing-$nature"), true)['price_ttc'], ['online', 'human']));
        }
    }

    private function add(array $fields, ?string $nature)
    {
        return $this->performAdminAction('POST', route('admin.invoices.draft', $this->invoice), $this->fields($fields + ($nature === null ? [] : ['service_nature' => $nature])));
    }

    private function change(InvoiceItem $line, array $fields)
    {
        return $this->performAdminAction('PATCH', $this->lineUrl($line), $this->fields($fields + $line->only('unit_price_ht', 'unit_price_ttc')));
    }

    private function lineUrl(InvoiceItem $line): string
    {
        return route('admin.invoices.updateitem', ['invoice' => $this->invoice, 'invoiceItem' => $line]);
    }

    private function fields(array $fields): array
    {
        return $fields + ['name' => 'Repair', 'description' => 'One hour', 'quantity' => 1, 'unit_price_ttc' => 120, 'unit_setup_ttc' => 0, 'unit_price_ht' => 100, 'unit_setup_ht' => 0];
    }

    private function line(array $values = []): InvoiceItem
    {
        return $this->invoice->items()->create($values + ['name' => 'Repair', 'description' => 'One hour', 'quantity' => 1, 'unit_price_ht' => 100, 'unit_price_ttc' => 100, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'service', 'related_id' => $this->createProductModel('active', 5, ['monthly' => 100])->id]);
    }

    private function assertTotals(float $net, float $tax): void
    {
        $this->invoice->refresh()->unsetRelation('items');
        $this->assertEqualsWithDelta([$net, $tax, $net + $tax], [(float) $this->invoice->subtotal, (float) $this->invoice->tax, (float) $this->invoice->total], 0.011);
    }
}
