<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * In pro forma mode a new checkout rewrites the unpaid invoice of the basket. A payment checked against the
 * former total must not settle the new one.
 */
class InvoiceChangedDuringPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $cheap;

    private Product $expensive;

    private Basket $basket;

    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Setting::updateSettings(['billing_mode' => 'proforma', 'store_currency' => 'USD', 'store_vat_enabled' => false]);
        $this->gateway = Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        $this->cheap = $this->createProductModel('active', 10, ['monthly' => 1]);
        $this->expensive = $this->createProductModel('active', 10, ['monthly' => 100]);
        $this->customer = Customer::factory()->create(['balance' => 5]);
        $this->customer->markEmailAsVerified();
        $this->basket = $this->createBasketForCustomer($this->customer);
    }

    private function checkout(Product $product): Invoice
    {
        $this->basket->rows()->delete();
        $this->basket->rows()->create(['product_id' => $product->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);

        return InvoiceService::createInvoiceFromBasket(Basket::find($this->basket->id), $this->gateway);
    }

    private function balance(): float
    {
        return (float) $this->customer->fresh()->balance;
    }

    public function test_a_payment_checked_before_the_invoice_changed_does_not_settle_it(): void
    {
        $this->checkout($this->cheap);
        // The copy a gateway holds while it waits for the answer of the payment provider.
        $checked = Invoice::firstOrFail();
        $this->assertSame($checked->id, $this->checkout($this->expensive)->id, 'the same invoice is rewritten');
        $checked->update(['external_id' => 'capture-1', 'paymethod' => 'paypal_express_checkout']);

        $this->assertFalse($checked->complete());
        $this->assertFalse($checked->complete());

        $invoice = Invoice::firstOrFail();
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->status);
        $this->assertSame(0, Service::count());
        $logs = InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::PAYMENT_MISMATCH)->get();
        $this->assertCount(1, $logs, 'money was taken: staff find it in the history of the invoice');
        $this->assertSame('capture-1', $logs->first()->context['external_id']);
        $this->assertSame('1.00 USD', $logs->first()->context['amount']);

        $this->assertTrue($invoice->complete(false), 'the payment of the new total is accepted');
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_the_balance_is_given_back_when_the_invoice_changes_between_the_debit_and_the_payment(): void
    {
        $invoice = $this->checkout($this->cheap);
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertRedirect();
        $changed = false;
        DB::listen(function ($query) use (&$changed) {
            if (! $changed && str_contains($query->sql, 'balance - ')) {
                $changed = true;
                $this->checkout($this->expensive);
            }
        });

        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'balance']))->assertSessionHas('error');

        $this->assertTrue($changed);
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertSame(0, Service::count());
        $this->assertEqualsWithDelta(5, $this->balance(), 0.001);
        $this->assertSame(0, InvoiceLog::where('status', InvoiceLog::PAYMENT_MISMATCH)->count(), 'nothing left to refund');
    }

    public function test_the_balance_is_debited_once_when_the_customer_comes_back_twice(): void
    {
        $invoice = $this->checkout($this->cheap);
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertRedirect();
        $nested = false;
        DB::listen(function ($query) use (&$nested, $invoice) {
            if (! $nested && str_contains($query->sql, 'balance - ')) {
                $nested = true;
                Invoice::find($invoice->id)->complete(false);
            }
        });

        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'balance']))->assertRedirect();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(5, $this->balance(), 0.001, 'the invoice was already paid by the other request');
    }

    public function test_a_checkout_never_rewrites_an_invoice_paid_meanwhile(): void
    {
        $paid = $this->checkout($this->cheap);
        Invoice::whereKey($paid->id)->update(['status' => Invoice::STATUS_PAID]);

        $new = $this->checkout($this->expensive);

        $this->assertNotSame($paid->id, $new->id);
        $this->assertSame(Invoice::STATUS_PAID, $paid->fresh()->status);
        $this->assertEqualsWithDelta(1, (float) $paid->fresh()->total, 0.001);
    }

    public function test_an_unchanged_invoice_is_paid_with_the_balance(): void
    {
        $invoice = $this->checkout($this->cheap);
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertRedirect();
        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'balance']))->assertSessionMissing('error');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEqualsWithDelta(4, $this->balance(), 0.001);
    }
}
