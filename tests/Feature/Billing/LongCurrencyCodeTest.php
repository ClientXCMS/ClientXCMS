<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\EReportingEntry;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\PaymentTransaction;
use App\Services\Billing\ElectronicProviderResolver;
use App\Services\Billing\EReportingService;
use App\Services\Store\CurrencyService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LongCurrencyCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        app(CurrencyService::class)->getCurrencies()->put('USDT', ['label' => 'Tether', 'translate' => 'currency.usdt', 'symbol' => '₮', 'code' => 'USDT']);
    }

    public function test_a_payment_keeps_a_currency_code_longer_than_three_letters_and_stays_out_of_the_electronic_report(): void
    {
        $this->mock(ElectronicProviderResolver::class)->shouldReceive('forReporting')->andReturn('test');
        $invoice = $this->invoice();

        $invoice->complete();

        $payment = PaymentTransaction::where('invoice_id', $invoice->id)->sole();
        $this->assertSame(['USDT', 12.0], [$payment->currency, (float) $payment->amount]);
        app(EReportingService::class)->recordPayment($payment);
        $this->assertSame(0, EReportingEntry::count());
    }

    public function test_the_staff_creates_and_settles_an_invoice_in_such_a_currency(): void
    {
        $invoice = $this->invoice();

        $this->performAdminAction('POST', route('admin.invoices.store'), ['customer_id' => $invoice->customer_id, 'currency' => 'USDT'], ['admin.create_invoices', 'admin.manage_invoices'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, Invoice::where('currency', 'USDT')->count());

        $form = ['status' => 'paid', 'paymethod' => $invoice->paymethod, 'notes' => 'Paid by transfer', 'fees' => 0, 'tax' => 0, 'currency' => 'USDT', 'due_date' => $invoice->due_date->format('Y-m-d H:i:s')];
        $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), $form, ['admin.manage_invoices'])->assertSessionHasNoErrors();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame('USDT', PaymentTransaction::where('invoice_id', $invoice->id)->sole()->currency);
    }

    private function invoice(): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => Customer::factory()->create()->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'USDT', 'balance' => 0, 'subtotal' => 12, 'tax' => 0, 'total' => 12]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'custom_item', 'related_id' => 0, 'quantity' => 1, 'unit_price_ht' => 12, 'unit_price_ttc' => 12, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0]);

        return $invoice->fresh();
    }
}
