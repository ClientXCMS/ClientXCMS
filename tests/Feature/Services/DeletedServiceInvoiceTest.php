<?php

namespace Tests\Feature\Services;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DeletedServiceInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        $this->customer = $this->createCustomerModel();
        $this->service = $this->createServiceModel($this->customer->id, 'active', ['monthly' => 10]);
        $this->service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)->startOfSecond()]);
    }

    #[TestWith(['delete'])]
    #[TestWith(['cancel'])]
    public function test_an_issued_invoice_keeps_its_lines_when_its_service_is_deleted(string $setting): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::INVOICE, $setting);
        $this->assertNotNull($invoice->issued_at);

        rescue(fn () => $this->service->fresh()->delete(), report: false);

        $this->assertServiceIsGoneAndInvoiceKept($invoice, Invoice::STATUS_CANCELLED);
    }

    public function test_an_invoice_numbered_for_good_is_closed_and_not_deleted(): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        $invoice->update(['invoice_number' => Invoice::generateInvoiceNumber(null, false)]);

        $this->service->fresh()->delete();

        $this->assertServiceIsGoneAndInvoiceKept($invoice, Invoice::STATUS_CANCELLED);
    }

    public function test_a_draft_numbered_for_good_is_closed_and_not_deleted(): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        $invoice->update(['invoice_number' => Invoice::generateInvoiceNumber(null, false), 'status' => Invoice::STATUS_DRAFT]);

        $this->service->fresh()->delete();

        $this->assertServiceIsGoneAndInvoiceKept($invoice, Invoice::STATUS_CANCELLED);
    }

    #[TestWith(['delete', 'deletion'])]
    #[TestWith(['cancel', 'deletion'])]
    #[TestWith(['cancel', 'cancellation'])]
    public function test_a_paid_invoice_stays_paid_when_its_service_ends(string $setting, string $end): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::INVOICE, $setting);
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);

        $service = $this->service->fresh();
        rescue(fn () => $end === 'deletion' ? $service->delete() : $service->cancel('Reason', new \DateTime, true), report: false);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertCount(1, $invoice->fresh()->items);
        $this->assertNull($invoice->fresh()->items->sole()->cancelled_at);
        $this->assertSame($end === 'deletion', Service::find($this->service->id) === null);
    }

    public function test_a_proforma_that_was_issued_or_paid_is_not_deleted(): void
    {
        $issued = $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        $issued->forceFill(['issued_at' => now()])->saveQuietly();
        rescue(fn () => $this->service->fresh()->delete(), report: false);
        $this->assertServiceIsGoneAndInvoiceKept($issued, Invoice::STATUS_CANCELLED);

        $this->service = $this->createServiceModel($this->customer->id, 'active', ['monthly' => 10]);
        $this->service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)->startOfSecond()]);
        $paid = $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        Invoice::whereKey($paid->id)->update(['status' => Invoice::STATUS_PAID]);
        $this->service->fresh()->delete();
        $this->assertServiceIsGoneAndInvoiceKept($paid, Invoice::STATUS_PAID);
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_FAILED])]
    #[TestWith([Invoice::STATUS_DRAFT])]
    public function test_a_proforma_is_still_deleted_with_its_only_service(string $status): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        Invoice::whereKey($invoice->id)->update(['status' => $status]);

        $this->service->fresh()->delete();

        $this->assertSoftDeleted($invoice);
        $this->assertSoftDeleted($this->service);
    }

    #[TestWith(['delete'])]
    #[TestWith(['cancel'])]
    public function test_an_invoice_whose_payment_is_on_its_way_stays_open_when_its_service_is_deleted(string $setting): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::PRO_FORMA, $setting);
        $invoice->markPaymentInProgress('debit_1');

        $this->service->fresh()->delete();

        $this->assertServiceIsGoneAndInvoiceKept($invoice, Invoice::STATUS_PENDING);
    }

    public function test_the_balance_paid_on_a_deleted_proforma_comes_back(): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        Setting::updateSettings(['store_currency' => $invoice->currency]);
        $this->customer->update(['balance' => 50]);
        $this->assertTrue($invoice->addBalance(4));

        $this->service->fresh()->delete();

        $this->assertSoftDeleted($invoice);
        $this->assertEquals(50, $this->customer->fresh()->balance);
    }

    public function test_a_deleted_service_is_taken_before_its_renewals_like_a_renewal_does(): void
    {
        $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        $renewal = $this->service->serviceRenewals()->sole()->id;
        [$held, $removals] = [null, []];
        DB::listen(function (QueryExecuted $query) use (&$held, &$removals, $renewal) {
            $sql = $query->toRawSql();
            if (str_contains($sql, "from `services` where `services`.`id` = {$this->service->id} ") && str_contains($sql, 'for update')) {
                $held = DB::transactionLevel();
            }
            if (str_starts_with($sql, 'update `service_renewals` set `deleted_at`') && str_contains($sql, "`id` in ($renewal)")) {
                $removals[] = $held === DB::transactionLevel();
            }
        });
        // A lock ends with its transaction.
        Event::listen(TransactionCommitted::class, function () use (&$held) {
            $held = null;
        });

        $this->service->fresh()->delete();

        $this->assertSame([true], $removals);
        $this->assertSoftDeleted($this->service);
    }

    public function test_an_invoice_is_deleted_once(): void
    {
        $invoice = $this->renewalInvoice(InvoiceService::PRO_FORMA, 'delete');
        $sameTime = Invoice::find($invoice->id);

        $this->assertTrue($invoice->deleteWithLines());
        $this->assertFalse($sameTime->deleteWithLines());

        $this->assertTrue($sameTime->trashed());
        $this->assertSame(1, $invoice->logs()->where('status', InvoiceLog::DELETE_INVOICE)->count());
    }

    private function renewalInvoice(string $mode, string $setting): Invoice
    {
        Setting::updateSettings(['billing_mode' => $mode, 'remove_pending_invoice_type' => $setting]);

        return ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->fresh();
    }

    private function assertServiceIsGoneAndInvoiceKept(Invoice $invoice, string $status): void
    {
        $stored = Invoice::find($invoice->id);
        $this->assertNotNull($stored);
        $this->assertSame($status, $stored->status);
        $this->assertCount(1, $stored->items);
        $this->assertSame((float) $invoice->total, (float) $stored->total);
        $this->assertSoftDeleted($this->service);
    }
}
