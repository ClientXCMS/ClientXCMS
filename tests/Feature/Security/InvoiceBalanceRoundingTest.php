<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

/**
 * Paying part of an invoice with the account balance must debit and credit the same amount in whole cents.
 * A sub-cent amount (0.005) was debited exactly from the customer but stored as 0.01 on the invoice.
 */
class InvoiceBalanceRoundingTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
    }

    private function proformaInvoice(Customer $customer, float $amount = 100): Invoice
    {
        Setting::updateSettings(['allow_add_balance_to_invoices' => 'true', 'billing_mode' => 'proforma']);
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PENDING,
            'currency' => 'EUR',
            'issued_at' => null,
        ]);
        InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'name' => 'Renewal', 'description' => 'Renewal', 'quantity' => 1,
            'unit_price_ht' => $amount, 'unit_price_ttc' => $amount, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);
        $invoice->recalculate();

        return $invoice->refresh();
    }

    public function test_sub_cent_amounts_are_refused_on_web_and_api(): void
    {
        $customer = Customer::factory()->create(['balance' => 10]);
        $invoice = $this->proformaInvoice($customer);
        $total = (float) $invoice->total;

        // API first: once logged in on the web guard, the API sees the session and refuses it.
        $token = $customer->createToken('client-api', ['client-api'])->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->postJson('/api/client/invoices/'.$invoice->uuid.'/balance', ['amount' => 0.005])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');
        $this->flushHeaders();

        $this->actingAs($customer)
            ->post(route('front.invoices.balance', ['invoice' => $invoice]), ['amount' => 0.005])
            ->assertSessionHasErrors('amount');
        $this->actingAs($customer)
            ->post(route('front.invoices.balance', ['invoice' => $invoice]), ['amount' => '1.234'])
            ->assertSessionHasErrors('amount');

        $this->assertEqualsWithDelta(10.0, (float) $customer->fresh()->balance, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->fresh()->balance, 0.0001);
        $this->assertEqualsWithDelta($total, (float) $invoice->fresh()->total, 0.0001);
    }

    public function test_model_rounds_to_cents_and_refuses_less_than_one_cent(): void
    {
        $customer = Customer::factory()->create(['balance' => 10]);
        $invoice = $this->proformaInvoice($customer);

        $this->assertFalse($invoice->addBalance(0.004));
        $this->assertTrue($invoice->addBalance(0.005)); // rounded to 0.01 on both sides
        $this->assertTrue($invoice->addBalance(1.234)); // rounded to 1.23 on both sides

        $this->assertEqualsWithDelta(10 - 1.24, (float) $customer->fresh()->balance, 0.0001);
        $this->assertEqualsWithDelta(1.24, (float) $invoice->fresh()->balance, 0.0001);
    }

    public function test_partial_payment_with_two_decimals_still_works(): void
    {
        $customer = Customer::factory()->create(['balance' => 10]);
        $invoice = $this->proformaInvoice($customer);
        $total = (float) $invoice->total;

        $this->actingAs($customer)
            ->post(route('front.invoices.balance', ['invoice' => $invoice]), ['amount' => '2.50'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertEqualsWithDelta(7.5, (float) $customer->fresh()->balance, 0.0001);
        $this->assertEqualsWithDelta(2.5, (float) $invoice->fresh()->balance, 0.0001);
        $this->assertEqualsWithDelta($total - 2.5, (float) $invoice->fresh()->total, 0.0001);
    }
}
