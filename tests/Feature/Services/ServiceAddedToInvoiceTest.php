<?php

namespace Tests\Feature\Services;

use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SharedInvoices;
use Tests\TestCase;

class ServiceAddedToInvoiceTest extends TestCase
{
    use RefreshDatabase, SharedInvoices;

    private Customer $customer;

    /** Waits for its payment and holds one service. */
    private Invoice $invoice;

    private Service $added;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA, 'remove_pending_invoice_type' => 'cancel']);
        $this->customer = $this->createCustomerModel();
        $this->invoice = $this->invoiceOf($this->renewableService());
        $this->added = $this->renewableService()->fresh();
    }

    public static function additions(): array
    {
        return [
            'added by the team' => [fn (Service $service, Invoice $invoice) => $invoice->addService($service)],
            'renewed on this invoice' => [fn (Service $service, Invoice $invoice) => ServiceService::createRenewalInvoice($service, 'monthly', InvoiceService::APPEND_SERVICE, $invoice->id)],
        ];
    }

    #[DataProvider('additions')]
    public function test_an_invoice_is_held_before_a_service_is_added_to_it(\Closure $add): void
    {
        $locks = $this->locksOf(fn () => $add($this->added, $this->invoice->fresh()));

        $this->assertSame([["services {$this->added->id}", "invoices {$this->invoice->id}"]], $locks);
        $this->assertSame($this->invoice->id, $this->added->fresh()->invoice_id);
        $this->assertEquals($this->invoice->fresh()->items->sum('unit_price_ht'), $this->invoice->fresh()->subtotal);
    }

    public static function closings(): array
    {
        return [
            'cancelled' => [fn (Invoice $invoice) => $invoice->cancel()],
            'deleted' => [fn (Invoice $invoice) => $invoice->deleteWithLines()],
            'erased' => [function (Invoice $invoice) {
                Service::where('invoice_id', $invoice->id)->toBase()->update(['invoice_id' => null]);
                ServiceRenewals::where('invoice_id', $invoice->id)->toBase()->delete();
                InvoiceItem::where('invoice_id', $invoice->id)->toBase()->delete();
                InvoiceLog::where('invoice_id', $invoice->id)->toBase()->delete();
                Invoice::whereKey($invoice->id)->toBase()->delete();
            }],
            'paid' => [fn (Invoice $invoice) => $invoice->complete()],
            'issued' => [fn (Invoice $invoice) => $invoice->forceFill(['issued_at' => now()])->saveQuietly()],
        ];
    }

    #[DataProvider('closings')]
    public function test_an_invoice_closed_meanwhile_takes_no_service(\Closure $close): void
    {
        $copy = $this->invoice->fresh();
        $this->onceAfter('select `invoice_id` from `services`', fn () => $close(Invoice::find($this->invoice->id)));

        $refusal = rescue(fn () => $copy->addService($this->added), fn (\Throwable $e) => $e, false);

        $this->assertSame(0, InvoiceItem::withTrashed()->where('related_id', $this->added->id)->where('type', 'renewal')->count());
        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('admin.invoices.draft.closed'), $refusal->getMessage());
        $this->assertNull($this->added->fresh()->invoice_id);
        $this->assertSame(0, ServiceRenewals::withTrashed()->where('service_id', $this->added->id)->count());
    }

    public function test_a_service_renewed_on_a_draft_is_invoiced_there_only_and_leaves_it_when_it_ends(): void
    {
        $draft = $this->draft();
        $kept = $this->serviceOn($draft);

        ServiceService::createRenewalInvoice($this->added, 'monthly', InvoiceService::APPEND_SERVICE, $draft->id);

        $this->assertNotContains($this->added->id, Service::getShouldCreateInvoice()->modelKeys());

        $this->added->fresh()->cancel('Moved', new \DateTime, true);

        $this->assertSame([$kept->id], $draft->fresh()->items->pluck('related_id')->all());
        $this->assertEquals([Invoice::STATUS_DRAFT, 25], [$draft->fresh()->status, $draft->fresh()->subtotal]);
    }

    public function test_the_two_invoices_of_a_moving_service_are_held_in_the_same_order_both_ways(): void
    {
        $other = $this->invoiceOf($this->added);
        $this->serviceOn($other);
        $this->serviceOn($this->invoice);
        $invoices = ["invoices {$this->invoice->id}", "invoices {$other->id}"];
        $held = fn (array $locks) => array_values(array_filter($locks[0], fn (string $lock) => str_starts_with($lock, 'invoices')));

        $this->assertSame($invoices, $held($this->locksOf(fn () => $this->invoice->fresh()->addService($this->added->fresh()))));
        $this->assertSame($invoices, $held($this->locksOf(fn () => $other->fresh()->addService($this->added->fresh()))));
        $this->assertSame($other->id, $this->added->fresh()->invoice_id);
    }

    public static function changes(): array
    {
        return self::additions() + [
            'renewed for another period' => [fn (Service $service) => ServiceService::createRenewalInvoice($service, 'quarterly')],
            'leaving a shared invoice' => [fn (Service $service, Invoice $invoice) => $invoice->withdrawService($invoice->items->first()->relatedType())],
            'paid' => [fn (Service $service, Invoice $invoice) => $invoice->complete()],
            'deleted' => [fn (Service $service) => $service->delete()],
        ];
    }

    #[DataProvider('changes')]
    public function test_the_renewals_of_the_other_services_stay_free(\Closure $change): void
    {
        $this->serviceOn($this->invoice);
        $searches = [];
        DB::listen(function (QueryExecuted $query) use (&$searches) {
            $held = str_starts_with($query->sql, 'update `service_renewals`') || preg_match('/ from `service_renewals` .* for update/', $query->sql);
            if ($held && ! preg_match('/ where ((`service_renewals`\.)?`id` (= \?|in \()|0 = 1 )/', $query->sql)) {
                $searches[] = $query->sql;
            }
        });

        $change($this->added, $this->invoice->fresh());

        $this->assertSame([], $searches);
    }

    public static function changesOfItsServices(): array
    {
        return [
            'moved to a draft' => [fn (Service $service, Invoice $invoice, Invoice $draft) => $draft->addService($service)],
            'renewed for another period' => [fn (Service $service) => ServiceService::createRenewalInvoice($service, 'quarterly')],
            'leaving' => [fn (Service $service, Invoice $invoice) => $invoice->withdrawService($service)],
            'replaced' => [fn (Service $service, Invoice $invoice) => $invoice->closeFor($service, 'renewal_replaced')],
            'cancelled' => [fn (Service $service, Invoice $invoice) => $invoice->cancel()],
            'cancelled by the customer' => [fn (Service $service, Invoice $invoice) => $invoice->cancelUnpaid()],
            'deleted' => [fn (Service $service, Invoice $invoice) => $invoice->deleteWithLines()],
        ];
    }

    #[DataProvider('changesOfItsServices')]
    public function test_a_change_given_up_after_some_attempts_leaves_no_trace(\Closure $change): void
    {
        [$service, $draft] = [$this->invoice->items->first()->relatedType(), $this->draft()];
        $joining = Service::factory()->count(10)->create(['customer_id' => $this->customer->id])->modelKeys();
        Notification::fake();
        Http::fake();
        [$writes, $events, $elsewhere] = [[], [], false];
        Event::listen('App\\*', function (string $event) use (&$events) {
            $events[] = $event;
        });
        DB::listen(function (QueryExecuted $query) use (&$writes, &$joining, &$elsewhere) {
            if ($elsewhere) {
                return;
            }
            if (! str_starts_with($query->sql, 'select')) {
                $writes[] = $query->sql;
            }
            if (str_starts_with($query->sql, 'select `id` from `services` where `invoice_id` in')) {
                $elsewhere = true;
                $this->assertNotEmpty($joining, 'The attempts must be limited.');
                Service::whereKey(array_pop($joining))->toBase()->update(['invoice_id' => $this->invoice->id]);
                $elsewhere = false;
            }
        });

        $refusal = rescue(fn () => $change($service->fresh(), $this->invoice->fresh(), $draft), fn (\Throwable $e) => $e, false);

        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('extensions.settings.processing_error'), $refusal->getMessage());
        $this->assertSame([[], []], [$writes, $events]);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_a_service_renewed_while_it_waits_on_a_draft_leaves_the_draft(): void
    {
        $draft = $this->draft();
        $draft->addService($this->added);
        $removed = $draft->items()->sole()->name;
        $kept = $this->serviceOn($draft);

        $renewal = ServiceService::createRenewalInvoice($this->added->fresh(), 'monthly');

        $this->assertSame([$renewal->id], $this->openLines($this->added)->pluck('invoice_id')->all());
        $this->assertSame([Invoice::STATUS_DRAFT, [$kept->id]], [$draft->fresh()->status, $draft->fresh()->items->pluck('related_id')->all()]);
        $this->assertEquals($draft->fresh()->items->sum('unit_price_ht'), $draft->fresh()->subtotal);
        $this->assertSame([$renewal->id, $draft->id], [$this->added->fresh()->invoice_id, $kept->fresh()->invoice_id]);
        $this->assertSame([$removed], InvoiceLog::where('invoice_id', $draft->id)->where('status', InvoiceLog::REMOVE_LINE)->get()->pluck('context.name')->all());

        $ends = $this->added->fresh()->expires_at;
        $renewal->fresh()->complete();
        $draft->fresh()->complete(allowClosed: true);

        $this->assertEquals([$ends->addMonth(), 1], [$this->added->fresh()->expires_at, $this->added->fresh()->renewals]);
    }

    public function test_a_service_leaves_its_draft_for_a_renewal_with_the_locks_of_all_the_services_of_the_draft_first(): void
    {
        $draft = $this->draft();
        $draft->addService($this->added);
        $kept = $this->serviceOn($draft);

        $locks = $this->locksOf(fn () => ServiceService::createRenewalInvoice($this->added->fresh(), 'monthly'));

        $this->assertSame([["services {$this->added->id}", "services {$kept->id}", "invoices {$draft->id}"]], $locks);
    }

    public function test_a_draft_closes_when_its_only_service_is_renewed(): void
    {
        $draft = $this->draft();
        $draft->addService($this->added);

        $renewal = ServiceService::createRenewalInvoice($this->added->fresh(), 'monthly');

        $this->assertSame([$renewal->id], $this->openLines($this->added)->pluck('invoice_id')->all());
        $this->assertSame([Invoice::STATUS_CANCELLED, Invoice::STATUS_PENDING], [$draft->fresh()->status, $renewal->fresh()->status]);
        $this->assertSame($renewal->id, $this->added->fresh()->invoice_id);
        $this->assertSame(1, InvoiceLog::where('invoice_id', $draft->id)->where('status', InvoiceLog::CANCEL_INVOICE)->count());
    }

    public function test_a_draft_that_no_longer_holds_a_service_stays_as_it_is_when_this_one_is_renewed(): void
    {
        $draft = $this->draft();
        $draft->addService($this->added);
        $draft->items()->sole()->delete();

        $renewal = ServiceService::createRenewalInvoice($this->added->fresh(), 'monthly');

        $this->assertSame([Invoice::STATUS_DRAFT, Invoice::STATUS_PENDING], [$draft->fresh()->status, $renewal->fresh()->status]);
        $this->assertSame([$renewal->id], $this->openLines($this->added)->pluck('invoice_id')->all());
    }

    public function test_a_service_is_not_renewed_when_its_draft_is_partly_paid_and_holds_something_else(): void
    {
        $draft = $this->draft();
        $draft->addService($this->added);
        $this->serviceOn($draft);
        Invoice::whereKey($draft->id)->update(['balance' => 5]);

        $refusal = rescue(fn () => ServiceService::createRenewalInvoice($this->added->fresh(), 'monthly'), fn (\Throwable $e) => $e, false);

        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('client.invoices.service_on_shared_invoice', ['number' => $draft->fresh()->identifier()]), $refusal->getMessage());
        $this->assertSame([Invoice::STATUS_DRAFT, 2], [$draft->fresh()->status, $draft->fresh()->items->count()]);
        $this->assertSame([$draft->id], $this->openLines($this->added)->pluck('invoice_id')->all());
    }

    #[TestWith(['monthly'])]
    #[TestWith(['quarterly'])]
    public function test_a_service_is_renewed_once_on_the_same_draft(string $billing): void
    {
        $draft = $this->draft();
        $draft->addService($this->added);

        $refusal = rescue(fn () => ServiceService::createRenewalInvoice($this->added->fresh(), $billing, InvoiceService::APPEND_SERVICE, $draft->id), fn (\Throwable $e) => $e, false);

        $this->assertCount(1, $this->openLines($this->added));
        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('admin.invoices.draft.renewal_pending', ['id' => $draft->id]), $refusal->getMessage());
        $this->assertSame($draft->id, $this->added->fresh()->invoice_id);
    }

    public static function writersOfAPaidPeriod(): array
    {
        $ofService = '/^select \* from `service_renewals` where `service_id` = \? and `status` = \? and ';

        return [
            'added to a draft' => [$ofService.'\S+`deleted_at` is null$/', fn (Service $service, Invoice $paid, Invoice $draft) => $draft->addService($service)],
            'renewed again' => [$ofService.'`renewed_at` is null and \S+`deleted_at` is null$/', fn (Service $service) => ServiceService::createRenewalInvoice($service, 'quarterly')],
            'invoice cancelled' => ['/^select \S+ from `service_renewals` where `invoice_id` = \? and `renewed_at` is null/', fn (Service $service, Invoice $paid) => $paid->cancel()],
        ];
    }

    #[DataProvider('writersOfAPaidPeriod')]
    public function test_a_period_recorded_as_renewed_meanwhile_stays_paid(string $read, \Closure $change): void
    {
        [$paid, $service] = $this->paidPeriodNotRecordedYet();
        $recorded = false;
        $this->onceAfter($read, function () use ($paid, &$recorded) {
            ServiceRenewals::markRenewed($paid->items->sole());
            $recorded = true;
        });

        $change($service, $paid, $this->draft());

        $this->assertTrue($recorded);
        $this->assertPeriodRenewed($paid);
    }

    #[TestWith(['added to a draft'])]
    #[TestWith(['renewed again'])]
    public function test_a_paid_period_is_recorded_as_renewed_after_another_change(string $change): void
    {
        [$paid, $service] = $this->paidPeriodNotRecordedYet();

        self::writersOfAPaidPeriod()[$change][1]($service, $paid, $this->draft());
        ServiceRenewals::markRenewed($paid->items->sole());

        $this->assertPeriodRenewed($paid);
    }

    #[TestWith([true, ServiceRenewals::STATUS_PAID])]
    #[TestWith([false, ServiceRenewals::STATUS_CANCELLED])]
    public function test_a_period_that_no_line_waits_for_is_closed_when_the_service_is_added(bool $renewed, string $expected): void
    {
        [$paid, $service] = $this->paidPeriodNotRecordedYet();
        ServiceRenewals::where('invoice_id', $paid->id)->update(['renewed_at' => $renewed ? now() : null]);

        $this->draft()->addService($service);

        $this->assertSame($expected, ServiceRenewals::where('invoice_id', $paid->id)->sole()->status);
    }

    public function test_a_cancelled_invoice_releases_its_waiting_period_only(): void
    {
        $waiting = ServiceRenewals::where('invoice_id', $this->invoice->id)->sole();
        $first = $waiting->replicate(['pending_lock_key'])->fill(['service_id' => $this->added->id, 'first_period' => true, 'status' => ServiceRenewals::STATUS_PAID]);
        $first->save();

        $this->invoice->cancel();

        $this->assertSame([$first->id], ServiceRenewals::where('invoice_id', $this->invoice->id)->where('status', ServiceRenewals::STATUS_PAID)->pluck('id')->all());
        $this->assertSoftDeleted($waiting);
        $this->assertSame(ServiceRenewals::STATUS_CANCELLED, ServiceRenewals::withTrashed()->find($waiting->id)->status);
    }

    private function openLines(Service $service)
    {
        return InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->whereNull(['delivered_at', 'cancelled_at'])->get();
    }

    /** Paid and delivered, just before its renewal is recorded. */
    private function paidPeriodNotRecordedYet(): array
    {
        $this->invoice->complete();
        ServiceRenewals::where('invoice_id', $this->invoice->id)->update(['status' => ServiceRenewals::STATUS_PENDING, 'renewed_at' => null]);
        $paid = $this->invoice->fresh();
        $this->assertNotNull($paid->items->sole()->delivered_at);

        return [$paid, $paid->items->sole()->relatedType()];
    }

    private function assertPeriodRenewed(Invoice $invoice): void
    {
        $period = ServiceRenewals::withTrashed()->where('invoice_id', $invoice->id)->sole();
        $this->assertSame([ServiceRenewals::STATUS_PAID, true, false], [$period->status, $period->renewed_at !== null, $period->trashed()]);
    }

    private function invoiceOf(Service $service): Invoice
    {
        $invoice = ServiceService::createRenewalInvoice($service->fresh(), 'monthly');

        return $invoice->fresh();
    }
}
