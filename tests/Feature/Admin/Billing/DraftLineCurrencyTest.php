<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DraftLineCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::updateSettings(['store_currency' => 'USD']);
        $this->invoice = InvoiceService::createFreshInvoice(Customer::factory()->create()->id, 'EUR', '');
    }

    public function test_the_form_of_a_line_offers_the_prices_in_the_currency_of_the_invoice(): void
    {
        $product = $this->createProductModel('active', 1, ['monthly' => 10, 'annually' => 100]);
        $this->createPriceModel($product->id, 'EUR', ['quarterly' => 30]);

        $this->withSession(['currency' => 'USD']);

        $form = $this->form($product);
        $this->assertSame('quarterly', $form->viewData('billing'));
        foreach ([$form, $this->edition($product)] as $page) {
            $this->assertSame([['quarterly', 30.0]], $this->offered($page));
            $page->assertDontSee(__('client.services.price_unavailable'));
        }
    }

    public function test_a_product_without_a_price_in_the_currency_keeps_its_periods_and_leaves_the_amount_to_the_staff(): void
    {
        $product = $this->createProductModel('active', 1, ['monthly' => 10, 'annually' => 100]);
        $this->createPriceModel($product->id, 'GBP', ['monthly' => 9]);

        foreach ([$this->form($product), $this->edition($product)] as $page) {
            $this->assertSame([['monthly', null], ['annually', null]], $this->offered($page));
            $page->assertSee(__('client.services.price_unavailable'));
        }
    }

    public function test_a_free_product_stays_free_in_every_currency(): void
    {
        $page = $this->form($this->createProductModel('active', 1, ['monthly' => 0]));

        $this->assertSame([['monthly', 0.0]], $this->offered($page));
        $page->assertSee(__('global.free'));
    }

    private function form(Product $product): TestResponse
    {
        return $this->performAdminAction('GET', route('admin.invoices.config', $this->invoice).'?related=product&related_id='.$product->id)->assertOk();
    }

    private function edition(Product $product): TestResponse
    {
        $this->performAdminAction('POST', route('admin.invoices.draft', $this->invoice), ['related' => 'product', 'related_id' => $product->id, 'name' => 'Line', 'unit_price_ttc' => 4, 'unit_setup_ttc' => 0, 'quantity' => 1, 'billing' => 'monthly'])->assertSessionHasNoErrors();

        return $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice))->assertOk();
    }

    private function offered(TestResponse $page): array
    {
        preg_match_all('/<input type="radio" name="billing" value="(\w+)"([^>]*)>/', $page->getContent(), $inputs, PREG_SET_ORDER);

        return array_map(fn (array $input) => [$input[1], preg_match('/data-pricing-online="([^"]*)"/', $input[2], $pricing) ? (float) json_decode(html_entity_decode($pricing[1]), true)['price_ht'] : null], $inputs);
    }
}
