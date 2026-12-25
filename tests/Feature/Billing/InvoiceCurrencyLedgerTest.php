<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\CustomItem;
use App\Models\Billing\ElectronicDocument;
use App\Models\Billing\EReportingEntry;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\PaymentTransaction;
use App\Services\Billing\ElectronicProviderResolver;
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

    public function test_only_an_invoice_in_an_iso_currency_enters_the_electronic_report(): void
    {
        $this->reportElectronically();

        $euros = $this->settle('eur');
        $this->settle('USDT');

        $this->assertSame(['EUR'], EReportingEntry::distinct()->pluck('currency')->all());
        $this->assertSame(['payment', 'transaction'], EReportingEntry::orderBy('type')->pluck('type')->all());
        $this->assertFalse($euros->electronicDocuments()->exists());
    }

    public function test_an_invoice_left_out_of_the_electronic_report_is_listed_once_for_a_manual_review(): void
    {
        $this->reportElectronically();

        $invoice = $this->settle('USDT');

        $documents = $invoice->electronicDocuments()->get();
        $this->assertSame([[ElectronicDocument::STATUS_FAILED, __('einvoicing.currency_outside_report', ['currency' => 'USDT'])]], $documents->map(fn ($document) => [$document->status, $document->last_error_message])->all());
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
