<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Store\Basket\Basket;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The total of an issued invoice is frozen: an instalment was taken from the balance, then the invoice refused it.
 */
class IssuedInvoiceBalancePaymentTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'allow_add_balance_to_invoices' => true]);
        $this->customer = Customer::factory()->create(['balance' => 20]);
        $this->customer->markEmailAsVerified();
    }

    private function invoice(string $mode): Invoice
    {
        Setting::updateSettings(['billing_mode' => $mode]);
        $basket = $this->createBasketForCustomer($this->customer);
        $basket->rows()->create(['product_id' => $this->createProductModel('active', 10, ['monthly' => 10])->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);

        return InvoiceService::createInvoiceFromBasket(Basket::find($basket->id), Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]))->fresh();
    }

    private function pay(Invoice $invoice, string $amount): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->post(route('front.invoices.balance', ['invoice' => $invoice]), ['amount' => $amount]);
    }

    private function balance(): float
    {
        return (float) $this->customer->fresh()->balance;
    }

    public function test_an_instalment_on_an_issued_invoice_is_refused_and_the_balance_is_kept(): void
    {
        $invoice = $this->invoice('invoice');
        $this->assertNotNull($invoice->issued_at);

        $this->pay($invoice, '4')->assertRedirect()->assertSessionHas('error', __('client.invoices.balance.full_only'));

        $this->assertEqualsWithDelta(20, $this->balance(), 0.001);
        $this->assertEqualsWithDelta(0, (float) $invoice->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(10, (float) $invoice->fresh()->total, 0.001);
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_the_client_api_refuses_it_too(): void
    {
        $invoice = $this->invoice('invoice');
        $token = $this->customer->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/client/invoices/'.$invoice->uuid.'/balance', ['amount' => 4])
            ->assertStatus(400)->assertJson(['error' => __('client.invoices.balance.full_only')]);

        $this->assertEqualsWithDelta(20, $this->balance(), 0.001);
    }

    public function test_an_issued_invoice_can_be_paid_in_full_with_the_balance(): void
    {
        $invoice = $this->invoice('invoice');

        $this->pay($invoice, '10')->assertSessionHas('success');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(10, $this->balance(), 0.001);
    }

    public function test_the_invoice_page_offers_what_can_be_paid(): void
    {
        $invoice = $this->invoice('invoice');
        $form = route('front.invoices.balance', ['invoice' => $invoice]);

        $this->page($invoice)->assertOk()->assertSee($form, false);
        $this->customer->update(['balance' => 4]);
        $this->page($invoice)->assertOk()->assertDontSee($form, false);
    }

    private function page(Invoice $invoice): \Illuminate\Testing\TestResponse
    {
        $response = $this->actingAs($this->customer->fresh())->get(route('front.invoices.show', ['invoice' => $invoice]));
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        return $response;
    }

    public function test_an_instalment_on_a_pro_forma_invoice_is_still_accepted(): void
    {
        $invoice = $this->invoice('proforma');
        $this->assertNull($invoice->issued_at);

        $this->pay($invoice, '4')->assertSessionHas('success');

        $this->assertEqualsWithDelta(16, $this->balance(), 0.001);
        $this->assertEqualsWithDelta(6, (float) $invoice->fresh()->total, 0.001);
    }

    public function test_an_instalment_that_cannot_be_written_gives_the_money_back(): void
    {
        $invoice = $this->invoice('proforma');
        Invoice::updating(function (Invoice $model) {
            throw_if($model->isDirty('balance'), new \RuntimeException('write refused'));
        });

        $this->pay($invoice, '4')->assertStatus(500);

        $this->assertEqualsWithDelta(20, $this->balance(), 0.001);
    }
}
