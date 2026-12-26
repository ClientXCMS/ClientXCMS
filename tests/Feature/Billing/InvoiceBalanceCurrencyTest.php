<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Core\LocaleService;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class InvoiceBalanceCurrencyTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        Setting::updateSettings(['store_currency' => 'EUR', 'allow_add_balance_to_invoices' => 'true', 'billing_mode' => 'proforma']);
    }

    public function test_balance_settles_an_invoice_in_the_store_currency_through_the_api(): void
    {
        [$customer, $invoice] = $this->fundedInvoiceIn('EUR');

        $this->payByApi($customer, $invoice);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_balance_does_not_settle_an_invoice_in_another_currency_through_the_api(): void
    {
        [$customer, $invoice] = $this->fundedInvoiceIn('GBP');
        $total = (float) $invoice->total;

        $response = $this->payByApi($customer, $invoice);

        $this->assertNotSame(Invoice::STATUS_PAID, $invoice->fresh()->status, 'the balance is held in the store currency and only settles invoices in that currency');
        $this->assertEqualsWithDelta($total, (float) $customer->fresh()->balance, 0.001);
        $response->assertStatus(400)->assertJson(['error' => __('client.invoices.balance.currency_mismatch')]);
    }

    public function test_balance_does_not_settle_an_invoice_in_another_currency_from_the_client_area(): void
    {
        [$customer, $invoice] = $this->fundedInvoiceIn('GBP');
        $total = (float) $invoice->total;

        $response = $this->actingAs($customer)->post(route('front.invoices.balance', ['invoice' => $invoice]), ['amount' => $total]);

        $this->assertNotSame(Invoice::STATUS_PAID, $invoice->fresh()->status, 'the balance is held in the store currency and only settles invoices in that currency');
        $this->assertEqualsWithDelta($total, (float) $customer->fresh()->balance, 0.001);
        $response->assertSessionHas('error', __('client.invoices.balance.currency_mismatch'));
    }

    public function test_balance_gateway_does_not_settle_an_invoice_in_another_currency(): void
    {
        $this->withoutVite();
        $this->seed(EmailTemplateSeeder::class);
        $this->seed(GatewaySeeder::class);
        [$customer, $invoice] = $this->fundedInvoiceIn('GBP');
        $total = (float) $invoice->total;
        $invoice->update(['paymethod' => 'balance']);

        $response = $this->actingAs($customer)->get('/gateways/'.$invoice->uuid.'/balance/return');

        $this->assertNotSame(Invoice::STATUS_PAID, $invoice->fresh()->status, 'the balance gateway only settles invoices in the store currency');
        $this->assertEqualsWithDelta($total, (float) $customer->fresh()->balance, 0.001);
        $response->assertSessionHas('error', __('client.invoices.balance.currency_mismatch'));
    }

    public function test_balance_gateway_settles_an_invoice_in_the_store_currency(): void
    {
        $this->withoutVite();
        $this->seed(EmailTemplateSeeder::class);
        $this->seed(GatewaySeeder::class);
        [$customer, $invoice] = $this->fundedInvoiceIn('EUR');
        $invoice->update(['paymethod' => 'balance']);

        $this->actingAs($customer)->get('/gateways/'.$invoice->uuid.'/balance/return');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_balance_is_not_applied_to_an_invoice_in_another_currency(): void
    {
        [$customer, $invoice] = $this->fundedInvoiceIn('GBP');
        $total = (float) $invoice->total;

        $this->assertFalse($invoice->addBalance($total), 'the balance only settles invoices in the store currency, whoever applies it');
        $this->assertNotSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta($total, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_balance_is_applied_to_an_invoice_in_the_store_currency(): void
    {
        [$customer, $invoice] = $this->fundedInvoiceIn('EUR');

        $this->assertTrue($invoice->addBalance((float) $invoice->total));
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_invoice_page_does_not_offer_the_balance_for_an_invoice_in_another_currency(): void
    {
        $this->withoutVite();
        [$customer, $invoice] = $this->fundedInvoiceIn('GBP');

        $this->showInvoice($customer, $invoice)
            ->assertOk()
            ->assertDontSee(route('front.invoices.balance', ['invoice' => $invoice]), false);
    }

    public function test_invoice_page_offers_the_balance_for_an_invoice_in_the_store_currency(): void
    {
        $this->withoutVite();
        [$customer, $invoice] = $this->fundedInvoiceIn('EUR');

        $this->showInvoice($customer, $invoice)
            ->assertOk()
            ->assertSee(route('front.invoices.balance', ['invoice' => $invoice]), false);
    }

    /**
     * @return array{0: Customer, 1: Invoice}
     */
    private function fundedInvoiceIn(string $currency): array
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PENDING,
            'currency' => $currency,
            'issued_at' => null,
        ]);
        InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'name' => 'Renewal', 'description' => 'Renewal', 'quantity' => 1,
            'unit_price_ht' => 100, 'unit_price_ttc' => 100, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);
        $invoice->recalculate();
        $invoice->refresh();
        $customer->update(['balance' => (float) $invoice->total]);

        return [$customer->fresh(), $invoice];
    }

    private function showInvoice(Customer $customer, Invoice $invoice)
    {
        $response = $this->actingAs($customer)->get(route('front.invoices.show', ['invoice' => $invoice]));
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        return $response;
    }

    private function payByApi(Customer $customer, Invoice $invoice)
    {
        $token = $customer->createToken('client-api', ['client-api'])->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->postJson('/api/client/invoices/'.$invoice->uuid.'/balance', ['amount' => (float) $invoice->total]);
    }
}
