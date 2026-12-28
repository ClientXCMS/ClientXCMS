<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

class IssuedInvoiceBalancePaymentTest extends TestCase
{
    use GatewayTestHelpers, RefreshDatabase;

    private Customer $customer;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        Notification::fake();
        Storage::fake('local');
        $this->customer = Customer::factory()->create(['balance' => 500]);
        $this->invoice = $this->invoiceOf120();
        $this->invoice->forceFill(['issued_at' => now()])->saveQuietly();
    }

    public function test_a_part_payment_is_recorded_without_changing_the_amounts_of_the_invoice(): void
    {
        $this->actingAs($this->customer)->post(route('front.invoices.balance', $this->invoice), ['amount' => 40])
            ->assertSessionHas('success', __('client.invoices.balance.success'));

        $this->assertInvoice(['subtotal' => 100, 'tax' => 20, 'total' => 120, 'balance' => 40, 'status' => Invoice::STATUS_PENDING]);
        $this->assertCustomerHas(460);
    }

    public function test_part_payments_settle_the_invoice_for_exactly_its_total(): void
    {
        $this->actingAs($this->customer);
        foreach ([40, 30, 200] as $amount) {
            $this->post(route('front.invoices.balance', $this->invoice), ['amount' => $amount])->assertSessionHas('success');
        }

        $this->assertInvoice(['total' => 120, 'status' => Invoice::STATUS_PAID]);
        $this->assertCustomerHas(380);
    }

    public function test_the_balance_gateway_charges_only_what_is_left(): void
    {
        $gateway = $this->createGateway('balance');
        $this->payFromBalance(40);
        $this->invoice->refresh()->update(['paymethod' => 'balance']);

        $gateway->processPayment($this->invoice, request());

        $this->assertInvoice(['total' => 120, 'status' => Invoice::STATUS_PAID]);
        $this->assertCustomerHas(380);
    }

    public function test_a_card_payment_of_what_is_left_settles_the_invoice(): void
    {
        $this->createGateway('stripe');
        $this->fakeStripePaymentIntent(8000);
        $this->payFromBalance(40);

        $this->postStripeEvent($this->stripeSession(12000));
        $this->assertInvoice(['status' => Invoice::STATUS_PENDING]);

        $this->postStripeEvent($this->stripeSession(8000));
        $this->assertInvoice(['total' => 120, 'status' => Invoice::STATUS_PAID]);
    }

    public function test_a_credit_applied_before_the_invoice_was_issued_is_not_deducted_twice(): void
    {
        $this->invoice = $this->invoiceOf120();
        $this->payFromBalance(40);
        $this->invoice->refresh()->forceFill(['issued_at' => now()])->saveQuietly();
        $this->assertInvoice(['total' => 80, 'balance' => 40]);

        $this->payFromBalance(30);
        $this->payFromBalance(200);

        $this->assertInvoice(['total' => 80, 'status' => Invoice::STATUS_PAID]);
        $this->assertCustomerHas(380);
    }

    public function test_the_customer_is_not_debited_when_the_part_payment_cannot_be_recorded(): void
    {
        Invoice::updating(fn (Invoice $invoice) => $invoice->isDirty('balance') ? throw new \RuntimeException('not recorded') : null);

        try {
            $this->payFromBalance(40);
            $this->fail('the failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('not recorded', $e->getMessage());
        }

        $this->assertInvoice(['balance' => 0, 'status' => Invoice::STATUS_PENDING]);
        $this->assertCustomerHas(500);
    }

    public function test_the_customer_is_refunded_when_the_invoice_closes_during_the_payment(): void
    {
        ActionLog::created(fn () => Invoice::whereKey($this->invoice->id)->toBase()->update(['status' => Invoice::STATUS_CANCELLED]));

        $this->assertFalse($this->payFromBalance(120));

        $this->assertInvoice(['status' => Invoice::STATUS_CANCELLED]);
        $this->assertCustomerHas(500);
    }

    public function test_a_payment_on_an_invoice_settled_meanwhile_leaves_the_balance_untouched(): void
    {
        $stale = Invoice::findOrFail($this->invoice->id);
        Invoice::whereKey($stale->id)->toBase()->update(['status' => Invoice::STATUS_PAID]);

        $this->assertFalse($stale->addBalance(40));

        $this->assertInvoice(['balance' => 0, 'status' => Invoice::STATUS_PAID]);
        $this->assertCustomerHas(500);
    }

    public function test_the_api_gives_what_is_left_to_pay(): void
    {
        $token = $this->customer->createToken('client-api', ['client-api'])->plainTextToken;
        $this->payFromBalance(40);

        $this->withToken($token)->getJson('/api/client/invoices')->assertOk()
            ->assertJsonPath('data.0.formatted_total', formatted_price(120, 'EUR'))->assertJsonPath('data.0.amount_due', 80);
        $this->postJson('/api/client/invoices/'.$this->invoice->uuid.'/balance', ['amount' => 100])->assertStatus(400)->assertJsonPath('error', __('client.invoices.balance.exceeds_total'));
    }

    public function test_the_invoice_page_shows_what_is_left_to_pay(): void
    {
        $this->payFromBalance(40);

        $page = $this->actingAs($this->customer)->get(route('front.invoices.show', $this->invoice));
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        $page->assertOk()->assertSeeInOrder([__('client.invoices.amount_due'), formatted_price(80, 'EUR')]);
    }

    private function payFromBalance(float $amount): bool
    {
        return Invoice::findOrFail($this->invoice->id)->addBalance($amount);
    }

    private function invoiceOf120(): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'EUR', 'issued_at' => null]);
        InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id, 'name' => 'Item', 'description' => 'Item', 'quantity' => 1, 'type' => 'custom_item',
            'unit_price_ht' => 100, 'unit_price_ttc' => 120, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);
        $invoice->unsetRelation('items');
        $invoice->recalculate();

        return $invoice->refresh();
    }

    private function stripeSession(int $amount): array
    {
        return [
            'metadata' => ['invoice_id' => $this->invoice->id, 'user_id' => $this->customer->id],
            'payment_status' => 'paid', 'payment_intent' => 'pi_test_proof', 'amount_subtotal' => $amount, 'amount_total' => $amount, 'currency' => 'eur',
        ];
    }

    private function assertInvoice(array $expected): void
    {
        $this->assertEquals($expected, $this->invoice->fresh()->only(array_keys($expected)));
    }

    private function assertCustomerHas(float $balance): void
    {
        $this->assertEqualsWithDelta($balance, (float) $this->customer->fresh()->balance, 0.001);
    }
}
