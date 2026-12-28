<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** What a customer paid from the balance on an unpaid invoice comes back once when that invoice is deleted, whoever deletes it. */
class DeletedInvoiceBalanceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $service;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'proforma', 'remove_pending_invoice' => 7, 'remove_pending_invoice_type' => 'delete']);
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->customer->markEmailAsVerified();
        $this->service = $this->createServiceModel($this->customer->id, prices: ['monthly' => 10])->refresh();
        $this->invoice = ServiceService::createRenewalInvoice($this->service, 'monthly')->fresh();
        $this->assertTrue($this->invoice->addBalance(4));
        $this->assertCustomerHas(96);
    }

    #[TestWith(['staff page'])]
    #[TestWith(['staff mass action'])]
    #[TestWith(['application api'])]
    #[TestWith(['service deleted'])]
    #[TestWith(['purge'])]
    public function test_the_instalment_comes_back_once(string $path): void
    {
        match ($path) {
            'staff page' => $this->performAdminAction('DELETE', route('admin.invoices.destroy', $this->invoice))->assertRedirect(),
            'staff mass action' => $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['action' => 'delete', 'ids' => (string) $this->invoice->id])->assertRedirect(),
            'application api' => $this->performAction('DELETE', '/api/application/invoices/'.$this->invoice->id, ['*'])->assertNoContent(),
            'service deleted' => $this->service->fresh()->delete(),
            'purge' => $this->purge(),
        };

        $this->assertSoftDeleted($this->invoice);
        $this->assertCustomerHas(100);
        $this->assertSame(0.0, (float) Invoice::withTrashed()->findOrFail($this->invoice->id)->balance);
    }

    private function purge(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['created_at' => now()->subDays(8)]);
        $this->artisan('clientxcms:invoice-delete')->assertSuccessful();
    }

    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    public function test_a_closed_invoice_gives_nothing_back(string $status): void
    {
        $readBefore = $this->invoice->fresh();
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => $status]);

        $readBefore->delete();

        $this->assertSoftDeleted($this->invoice);
        $this->assertCustomerHas(96);
    }

    public function test_an_invoice_cancelled_then_deleted_gives_it_back_once(): void
    {
        $readBefore = $this->invoice->fresh();
        $this->invoice->fresh()->cancel();
        $this->assertCustomerHas(100);

        $readBefore->delete();

        $this->assertCustomerHas(100);
    }

    /** Staff note there a payment made elsewhere, a quote the discount that was agreed. */
    public function test_an_amount_that_did_not_come_from_the_balance_is_not_credited(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['balance' => 7]);

        $this->invoice->fresh()->delete();

        $this->assertCustomerHas(100);
    }

    private function assertCustomerHas(float $balance): void
    {
        $this->assertSame($balance, round((float) DB::table('customers')->where('id', $this->customer->id)->value('balance'), 2));
    }
}
