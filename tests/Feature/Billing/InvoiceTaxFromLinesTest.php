<?php

namespace Tests\Feature\Billing;

use App\Core\Environment\RuntimeEnvironment;
use App\DTO\Admin\Invoice\AddProductToInvoiceDTO;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Billing\InvoiceService;
use App\Services\Core\LocaleService;
use App\Services\SettingsService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvoiceTaxFromLinesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = app(SettingsService::class);
        $settings->set('store_vat_enabled', true);
        $settings->set('store_vat_rate', TaxesService::VAT_RATE_BY_COUNTRY);
        $settings->set('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED);
        $settings->save();
        RuntimeEnvironment::put(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
    }

    public function test_an_unissued_invoice_keeps_the_rate_of_its_lines_when_its_customer_moves(): void
    {
        $invoice = $this->draft();
        $this->line($invoice, 100, 119);
        $invoice->customer->update(['country' => 'BE']);
        $this->line($invoice, 100, 121);

        Invoice::find($invoice->id)->recalculate();

        $this->assertAmounts(200, 40, 240, $invoice);
        $this->assertSame([19.0, 21.0], $this->rates($invoice));
    }

    public function test_a_line_written_without_tax_adds_no_tax_to_its_invoice(): void
    {
        $invoice = $this->draft();
        $this->line($invoice, 50, 50);
        $this->line($invoice, 100, 119);

        Invoice::find($invoice->id)->recalculate();

        $this->assertAmounts(150, 19, 169, $invoice);
        $this->assertSame([0.0, 19.0], $this->rates($invoice));
    }

    public function test_a_line_records_the_rate_of_its_customer_and_not_a_ratio_of_rounded_amounts(): void
    {
        $invoice = $this->draft();

        $this->assertSame(19.0, (float) $this->line($invoice, 0.03, 0.04)->vat_rate);
        $this->assertSame(19.0, (float) $this->line($invoice, 8.39, 9.99)->vat_rate);
        $this->assertSame(20.0, (float) $this->line($invoice, 100, 120)->vat_rate);
    }

    public function test_the_tax_of_a_rate_is_rounded_once_and_shared_by_its_lines(): void
    {
        $invoice = $this->draft();
        foreach (range(1, 10) as $ignored) {
            $this->line($invoice, 0.33, 0.33 * 1.19);
        }

        Invoice::find($invoice->id)->recalculate();

        $this->assertAmounts(3.3, 0.63, 3.93, $invoice);
        $this->assertSame(0.63, round(array_sum($invoice->fresh()->lineTaxes()), 2));
    }

    public function test_a_line_recorded_before_the_rates_uses_the_rate_of_the_customer(): void
    {
        $invoice = $this->draft();
        InvoiceItem::whereKey($this->line($invoice, 100, 119)->id)->toBase()->update(['vat_rate' => null]);

        Invoice::find($invoice->id)->recalculate();

        $this->assertAmounts(100, 19, 119, $invoice);
    }

    public function test_an_order_with_a_coupon_and_an_option_is_invoiced_as_the_sum_of_its_lines(): void
    {
        [$product, $option] = $this->createProductModelWithOption();
        $product->pricing()->update(['monthly' => 20000, 'setup_monthly' => 50]);
        \App\Services\Store\PricingService::forgot();
        $basket = $this->createBasketForCustomer(Customer::factory()->create(['country' => 'DE']));
        $basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD', 'options' => json_encode([$option->key => 'test'])]);
        $basket->update(['coupon_id' => $this->createCouponModel('percent', ['monthly' => 10, 'setup_monthly' => 50])->id]);
        $basket = $basket->fresh();
        $optionPrice = $basket->rows->first()->optionRecurringPayment() + $basket->rows->first()->optionSetup();
        $this->assertGreaterThan(0, $optionPrice);
        $subtotal = 18025 + $optionPrice;

        $invoice = InvoiceService::createInvoiceFromBasket($basket, $this->createGatewayModel());

        $this->assertAmounts($subtotal, round($subtotal * 0.19, 2), round($subtotal * 1.19, 2), $invoice);
        $this->assertEqualsWithDelta((float) $invoice->fresh()->total, TaxesService::withCustomer($invoice->customer, fn () => $basket->fresh()->total()), 0.005);
        $this->assertSame([19.0, 19.0], $this->rates($invoice));
    }

    public function test_a_large_discount_recorded_with_a_thousands_separator_is_counted_in_full(): void
    {
        $invoice = $this->draft();
        $this->line($invoice, 12345, 12345 * 1.19)->update(['discount' => ['code' => 'OLD', 'type' => 'percent', 'sub_price' => '1,234.50', 'sub_setup' => '0.00', 'value_price' => 10, 'value_setup' => 0]]);

        Invoice::find($invoice->id)->recalculate();

        $this->assertAmounts(11110.5, 2111, 13221.5, $invoice);
    }

    public function test_a_large_discount_is_shown_in_full_however_it_was_recorded(): void
    {
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $invoice = $this->draft();
        $discount = ['code' => 'OLD', 'type' => 'percent', 'sub_price' => '1,234.50', 'sub_setup' => '1,500.00', 'value_price' => 10, 'value_setup' => 10];
        $line = $this->line($invoice, 12345, 12345 * 1.19, 15000);
        $line->update(['discount' => $discount]);
        Invoice::find($invoice->id)->recalculate();
        $invoice->fresh()->update(['status' => Invoice::STATUS_PENDING]);
        $amounts = array_map(fn (float $amount) => '-'.formatted_price($amount, $invoice->currency), [1234.5, 1500, 2734.5]);

        $this->actingAs($invoice->customer)->get(route('front.invoices.show', $invoice))->assertOk()->assertSeeInOrder($amounts);
        $this->performAdminAction('GET', route('admin.invoices.show', $invoice))->assertOk()->assertSeeInOrder($amounts);
        $this->view('front.billing.invoices.pdf', ['invoice' => $invoice->fresh(), 'customer' => $invoice->customer, 'address' => $invoice->fresh()->billing_address, 'fiscalParties' => $invoice->fresh()->fiscalPartiesForPdf(), 'logoSrc' => '', 'color' => '#fff', 'primaryColor' => '#000'])
            ->assertSeeInOrder($amounts);

        $line = $line->fresh();
        $line->getDiscount();
        $line->update(['name' => 'Renamed']);
        $this->assertSame($discount, json_decode($line->fresh()->getRawOriginal('discount'), true));
    }

    public function test_an_order_checked_out_again_keeps_the_credit_already_applied(): void
    {
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);
        $basket = $this->createBasketForCustomer(Customer::factory()->create(['country' => 'DE']));
        $basket->rows()->create(['product_id' => $this->createProductModel('active', 10, ['monthly' => 100])->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);
        $gateway = $this->createGatewayModel();
        $invoice = InvoiceService::createInvoiceFromBasket($basket->fresh(), $gateway);
        $invoice->update(['balance' => 40]);

        InvoiceService::createInvoiceFromBasket($basket->fresh(), $gateway);

        $this->assertAmounts(100, 19, 79, $invoice);
    }

    public function test_a_line_edited_by_staff_keeps_its_rate_until_its_amounts_say_otherwise(): void
    {
        $invoice = $this->draft();
        $line = $this->line($invoice, 100, 119);
        $invoice->customer->update(['country' => 'BE']);

        $this->edit($invoice, $line, 8.39, 9.99);
        $this->assertAmounts(8.39, 1.59, 9.98, $invoice);
        $this->assertSame([19.0], $this->rates($invoice));

        $this->edit($invoice, $line, 200, 242);
        $this->assertAmounts(200, 42, 242, $invoice);

        $this->edit($invoice, $line, 200, 200);
        $this->assertAmounts(200, 0, 200, $invoice);
        $this->assertSame('zero', $line->fresh()->tax_category);

        $this->edit($invoice, $line, 200, 242);
        $this->assertAmounts(200, 42, 242, $invoice);
        $this->assertSame('standard', $line->fresh()->tax_category);
    }

    #[TestWith(['percent', 30.0, 15.0])]
    #[TestWith(['fixed', 10.0, 30.0])]
    public function test_the_coupon_of_a_line_edited_by_staff_counts_its_quantity_as_the_basket_does(string $type, float $price, float $setup): void
    {
        $invoice = $this->draft();
        $line = $this->line($invoice, 100, 119);
        $coupon = $this->createCouponModel($type, ['monthly' => 10, 'setup_monthly' => 50]);

        $this->edit($invoice, $line, 100, 119, ['quantity' => 3, 'unit_setup_ht' => 10, 'unit_setup_ttc' => 11.9, 'coupon_id' => $coupon->id]);

        $discount = $line->fresh()->getDiscount();
        $this->assertSame([$price, $setup], [(float) $discount->sub_price, (float) $discount->sub_setup]);
        $subtotal = 330 - $price - $setup;
        $this->assertAmounts($subtotal, $subtotal * 0.19, $subtotal * 1.19, $invoice);
    }

    public function test_the_coupon_of_a_line_follows_the_billing_period_chosen_by_staff(): void
    {
        $invoice = $this->draft();
        $line = $this->line($invoice, 100, 119);
        $coupon = $this->createCouponModel('percent', ['monthly' => 10, 'annually' => 25]);

        $this->edit($invoice, $line, 100, 119, ['billing' => 'annually', 'coupon_id' => $coupon->id]);

        $line->refresh();
        $this->assertSame('annually', $line->billing());
        $this->assertSame([25.0, 25.0], [(float) $line->getDiscount()->value_price, (float) $line->getDiscount()->sub_price]);
        $this->assertAmounts(75, 14.25, 89.25, $invoice);

        // A form sent without a period keeps the discount of the period of the line.
        $this->edit($invoice, $line, 100, 119, ['coupon_id' => $coupon->id]);
        $this->assertSame(25.0, (float) $line->fresh()->getDiscount()->sub_price);
    }

    public function test_a_paid_invoice_never_changes_its_amounts(): void
    {
        $invoice = $this->draft();
        $line = $this->line($invoice, 100, 119);
        $invoice->forceFill(['subtotal' => 100, 'tax' => 21, 'total' => 121, 'status' => Invoice::STATUS_PAID, 'paid_at' => now(), 'issued_at' => now()])->saveQuietly();

        $this->performAdminAction('POST', route('admin.invoices.cancelitem', [$invoice, $line]))->assertRedirect()->assertSessionHas('success');
        $this->assertNotNull($line->fresh()->cancelled_at);
        $this->performAdminAction('POST', route('admin.invoices.draft', $invoice), [
            'name' => 'Extra', 'description' => 'Extra', 'quantity' => 1, 'related' => 'custom_item', 'related_id' => 0,
            'unit_price_ht' => 10, 'unit_price_ttc' => 11.9, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ])->assertRedirect()->assertSessionHas('error', __('admin.invoices.draft.notallowed'));

        $this->assertAmounts(100, 21, 121, $invoice);
        $this->assertSame([19.0], $this->rates($invoice));
        $this->expectException(\LogicException::class);
        Invoice::find($invoice->id)->recalculate();
    }

    public function test_a_product_added_to_an_invoice_is_described_with_its_own_setup_fees(): void
    {
        $invoice = $this->draft();
        $dto = new AddProductToInvoiceDTO($invoice, $this->createProductModel(), [
            'name' => 'Line', 'quantity' => 2, 'unit_price_ttc' => 119, 'unit_setup_ttc' => 11.9,
        ]);

        $this->assertEqualsWithDelta(10, $dto->setup(false), 0.001);
        $this->assertEqualsWithDelta(20, $dto->setup(), 0.001);
        $line = $dto->toArray();
        $this->assertEqualsWithDelta(20, $line['setupfee'], 0.001);
        $this->assertEqualsWithDelta(220, $line['subtotal'], 0.001);
        $this->assertEqualsWithDelta(41.8, $line['tax'], 0.001);
        $this->assertEqualsWithDelta(261.8, $line['total'], 0.001);
    }

    private function draft(): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => Customer::factory()->create(['country' => 'DE'])->id, 'status' => Invoice::STATUS_DRAFT, 'balance' => 0]);
        $invoice->items()->delete();

        return $invoice->fresh();
    }

    private function line(Invoice $invoice, float $ht, float $ttc, float $setup = 0): InvoiceItem
    {
        return Invoice::find($invoice->id)->items()->create([
            'name' => 'Line', 'description' => 'Line', 'quantity' => 1, 'type' => 'renewal', 'data' => [],
            'related_id' => $this->createServiceModel($invoice->customer_id)->id,
            'unit_price_ht' => $ht, 'unit_price_ttc' => $ttc, 'unit_setup_ht' => $setup, 'unit_setup_ttc' => $setup * 1.19,
        ]);
    }

    private function edit(Invoice $invoice, InvoiceItem $line, float $ht, float $ttc, array $fields = []): void
    {
        $this->performAdminAction('PATCH', route('admin.invoices.updateitem', [$invoice, $line]), $fields + [
            'name' => 'Line', 'quantity' => 1, 'unit_price_ht' => $ht, 'unit_price_ttc' => $ttc, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ])->assertRedirect()->assertSessionHas('success');
    }

    private function rates(Invoice $invoice): array
    {
        return InvoiceItem::where('invoice_id', $invoice->id)->orderBy('id')->pluck('vat_rate')->map(fn ($rate) => (float) $rate)->all();
    }

    private function assertAmounts(float $subtotal, float $tax, float $total, Invoice $invoice): void
    {
        $fresh = Invoice::findOrFail($invoice->id);
        $this->assertSame([round($subtotal, 2), round($tax, 2), round($total, 2)], array_map('floatval', [$fresh->subtotal, $fresh->tax, $fresh->total]));
    }
}
