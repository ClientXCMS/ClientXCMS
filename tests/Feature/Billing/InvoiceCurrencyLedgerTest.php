<?php

namespace Tests\Feature\Billing;

use App\Jobs\Billing\SubmitEReportingPeriod;
use App\Models\Account\Customer;
use App\Models\Billing\CustomItem;
use App\Models\Billing\ElectronicDocument;
use App\Models\Billing\EReportingEntry;
use App\Models\Billing\EReportingPeriod;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\PaymentTransaction;
use App\Services\Billing\ElectronicProviderResolver;
use App\Services\Billing\EReportingService;
use App\Services\Core\LocaleService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvoiceCurrencyLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        Storage::fake('local');
    }

    #[TestWith(['usdt', 'USDT'])]
    #[TestWith(['EUR', 'EUR'])]
    public function test_an_invoice_is_settled_and_recorded_in_its_own_currency(string $currency, string $recorded): void
    {
        $invoice = $this->settle($currency);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->status);
        $this->assertSame([[$recorded, '19.90']], PaymentTransaction::where('invoice_id', $invoice->id)->get()->map(fn ($payment) => [$payment->currency, $payment->amount])->all());
    }

    #[TestWith(['USDT'])]
    #[TestWith(['USD'])]
    public function test_only_an_invoice_in_the_currency_of_the_electronic_report_enters_it(string $other): void
    {
        $this->reportElectronically();

        $euros = $this->settle('eur');
        $this->settle($other);

        $this->assertSame(['EUR'], EReportingEntry::distinct()->pluck('currency')->all());
        $this->assertSame(['payment', 'transaction'], EReportingEntry::orderBy('type')->pluck('type')->all());
        $this->assertFalse($euros->electronicDocuments()->exists());
    }

    #[TestWith(['USDT'])]
    #[TestWith(['usd'])]
    public function test_an_invoice_left_out_of_the_electronic_report_is_listed_once_for_a_manual_review(string $currency): void
    {
        $this->reportElectronically();

        $invoice = $this->settle($currency);

        $this->assertListedForReview($invoice, $currency);
    }

    public function test_the_payment_of_an_invoice_sent_on_its_own_is_listed_too_when_it_is_left_out_of_the_report(): void
    {
        $this->reportElectronically();
        $settings = app(SettingsService::class);
        $settings->set('einvoicing_activation_date', now()->addDay()->toDateString());
        $settings->save();
        $invoice = $this->settle('USD');
        $this->assertFalse($invoice->electronicDocuments()->exists());

        app(EReportingService::class)->recordPayment(PaymentTransaction::where('invoice_id', $invoice->id)->sole());

        $this->assertListedForReview($invoice, 'USD');
    }

    public function test_a_period_recorded_before_adds_up_its_own_currency_only_and_lists_the_other_invoices(): void
    {
        $euros = $this->settle('EUR');
        $dollars = $this->settle('USD');
        $period = EReportingPeriod::create(['type' => 'transaction', 'provider' => 'local', 'regime' => 'real_normal_monthly', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'due_at' => now(), 'status' => 'open', 'idempotency_key' => 'period']);
        foreach ([[$euros, $euros, 'EUR', 100], [$dollars, $dollars, 'USD', 70], [$dollars, PaymentTransaction::where('invoice_id', $dollars->id)->sole(), 'USD', 30]] as $index => [$invoice, $source, $currency, $amount]) {
            $period->entries()->create([
                'source_type' => $source::class, 'source_id' => $source->id, 'type' => 'transaction', 'fiscal_date' => '2026-11-10', 'customer_scope' => 'domestic_b2c', 'country' => 'FR', 'currency' => $currency,
                'vat_rate' => 20, 'amount_ht' => $amount, 'amount_tax' => $amount / 5, 'amount_ttc' => $amount * 1.2, 'fingerprint' => 'entry-'.$index,
            ]);
        }

        SubmitEReportingPeriod::dispatchSync($period);

        $period->refresh();
        $this->assertSame('accepted', $period->status);
        $this->assertSame(['ht' => '100.00', 'tax' => '20.00', 'ttc' => '120.00'], $period->totals);
        $this->assertStringContainsString('<amount_ttc>120.00</amount_ttc>', Storage::disk('local')->get($period->artifact_path));
        $this->assertListedForReview($dollars, 'USD');
        $this->assertFalse($euros->electronicDocuments()->exists());
    }

    private function assertListedForReview(Invoice $invoice, string $currency): void
    {
        $message = __('einvoicing.currency_outside_report', ['currency' => strtoupper($currency), 'report' => 'EUR']);
        $this->assertSame([[ElectronicDocument::STATUS_FAILED, $message]], $invoice->electronicDocuments()->get()->map(fn ($document) => [$document->status, $document->last_error_message])->all());
    }

    private function reportElectronically(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('einvoicing_enabled', true);
        $settings->save();
        $this->partialMock(ElectronicProviderResolver::class)->shouldReceive('forReporting')->andReturn('test');
    }

    private function settle(string $currency): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => Customer::factory()->create(['customer_type' => Customer::TYPE_INDIVIDUAL])->id, 'invoice_number' => Invoice::generateInvoiceNumber(), 'status' => Invoice::STATUS_PENDING, 'currency' => $currency, 'subtotal' => 19.9, 'tax' => 0, 'total' => 19.9, 'balance' => 0]);
        $invoice->items()->delete();
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => CustomItem::CUSTOM_ITEM, 'related_id' => CustomItem::create(['name' => 'Line', 'description' => ''])->id, 'operation_category' => 'services', 'quantity' => 1, 'unit_price_ht' => 19.9, 'unit_price_ttc' => 19.9, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 0]);
        $invoice->fresh()->complete();

        return $invoice->fresh();
    }
}
