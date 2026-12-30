<?php

namespace Tests\Feature\Services;

use App\Events\Core\Invoice\InvoiceCancelled;
use App\Events\Core\Invoice\InvoiceCompleted;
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
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PaidInvoiceOfEndingServiceTest extends TestCase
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
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA, 'remove_pending_invoice_type' => 'cancel']);
        $this->customer = $this->createCustomerModel();
        $this->service = $this->createServiceModel($this->customer->id, 'active', ['monthly' => 10]);
        $this->service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)->startOfSecond()]);
        $this->invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->fresh();
        $this->service->fresh()->update(['invoice_id' => $this->invoice->id]);
    }

    public static function ends(): array
    {
        return [
            'cancelled at once' => [fn (Service $service) => $service->cancel('Reason', new \DateTime, true)],
            'cancelled at the end of the period' => [fn (Service $service) => $service->cancel('Reason', $service->expires_at, false)],
            'expiration' => [fn (Service $service) => $service->expire()],
            'deletion' => [fn (Service $service) => $service->delete()],
            'deletion, when unpaid invoices are deleted' => [function (Service $service) {
                Setting::updateSettings(['remove_pending_invoice_type' => 'delete']);
                $service->delete();
            }],
            'expiration then deletion' => [fn (Service $service) => ServiceService::terminateAndDelete($service)],
            'delivery cancelled by the team' => [fn (Service $service) => ServiceService::changeServiceStatus(new Request, $service, 'cancel_delivery')],
        ];
    }

    #[DataProvider('ends')]
    public function test_an_invoice_paid_while_its_service_ends_stays_paid(\Closure $end): void
    {
        $ending = Service::with(['invoice', 'serviceRenewals.invoice'])->find($this->service->id);
        $this->assertTrue(Invoice::find($this->invoice->id)->complete());

        $end($ending);

        $stored = Invoice::find($this->invoice->id);
        $this->assertSame(Invoice::STATUS_PAID, $stored?->status);
        $this->assertNotNull($stored->paid_at);
        $this->assertCount(1, $stored->items);
        $this->assertSame(0, $stored->logs()->where('status', InvoiceLog::CANCEL_INVOICE)->count());
    }

    public function test_the_copy_of_an_invoice_paid_while_its_service_ends_tells_that_it_is_paid(): void
    {
        Event::fake([InvoiceCancelled::class]);
        $ending = $this->service->fresh();
        $copy = $ending->invoice;
        Invoice::whereKey($copy->id)->update(['status' => Invoice::STATUS_PAID]);

        $copy->withdrawService($ending);

        $this->assertSame(Invoice::STATUS_PAID, $copy->status);
        $this->assertNull($copy->items()->sole()->cancelled_at);
        Event::assertNotDispatched(InvoiceCancelled::class);
    }

    public function test_an_invoice_whose_awaited_payment_arrives_while_its_service_ends_keeps_its_renewal(): void
    {
        $this->invoice->markPaymentInProgress('debit_1');
        $ending = $this->service->fresh();
        $copy = $ending->invoice;
        Invoice::whereKey($copy->id)->update(['status' => Invoice::STATUS_PAID]);

        $copy->withdrawService($ending);

        $this->assertSame(Invoice::STATUS_PAID, $copy->status);
        $this->assertSame($copy->id, $this->service->fresh()->invoice_id);
        $this->assertSame(ServiceRenewals::STATUS_PENDING, ServiceRenewals::where('invoice_id', $copy->id)->sole()->status);
        $this->assertSame(0, $copy->logs()->where('status', InvoiceLog::OUTDATED_INVOICE)->count());
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_FAILED])]
    #[TestWith([Invoice::STATUS_DRAFT])]
    public function test_an_unpaid_invoice_closes_with_its_only_service(string $status): void
    {
        Event::fake([InvoiceCancelled::class]);
        Invoice::whereKey($this->invoice->id)->update(['status' => $status]);
        $ending = $this->service->fresh();
        $copy = $ending->invoice;

        $copy->withdrawService($ending);

        $this->assertSame([Invoice::STATUS_CANCELLED, Invoice::STATUS_CANCELLED], [$copy->status, $copy->fresh()->status]);
        $this->assertNotNull($copy->items()->sole()->cancelled_at);
        $this->assertNull($this->service->fresh()->invoice_id);
        $this->assertSame(0, ServiceRenewals::where('invoice_id', $copy->id)->count());
        Event::assertDispatchedTimes(InvoiceCancelled::class, 1);
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_DRAFT])]
    public function test_an_invoice_whose_payment_is_on_its_way_stays_open_and_releases_its_service(string $status): void
    {
        $this->invoice->markPaymentInProgress('debit_1');
        Invoice::whereKey($this->invoice->id)->update(['status' => $status]);
        $ending = $this->service->fresh();
        $copy = $ending->invoice;

        $copy->withdrawService($ending);

        $this->assertSame([$status, $status], [$copy->status, $copy->fresh()->status]);
        $this->assertNull($this->service->fresh()->invoice_id);
        $this->assertSame(0, ServiceRenewals::where('invoice_id', $copy->id)->count());
        $this->assertSame(['reason' => 'service_ended', 'service_id' => $ending->id], $copy->logs()->where('status', InvoiceLog::OUTDATED_INVOICE)->sole()->context);
    }

    #[TestWith(['cancelled at once', Service::STATUS_CANCELLED])]
    #[TestWith(['expiration', Service::STATUS_EXPIRED])]
    public function test_the_line_paid_while_its_service_ends_is_refused_and_the_team_reads_it_on_the_invoice(string $end, string $status): void
    {
        $this->service->fresh()->update(['expires_at' => now()->addMinute()]);
        $this->travel(2)->minutes();
        $ending = Service::with('invoice')->find($this->service->id);
        Invoice::whereKey($this->invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);

        self::ends()[$end][0]($ending);
        // The payment goes on: its delivery finds the service ended.
        event(new InvoiceCompleted(Invoice::find($this->invoice->id)));
        $this->artisan('invoices:delivery')->run();

        $this->assertSame($status, $this->service->fresh()->status);
        $this->assertNull($this->invoice->items()->sole()->delivered_at);
        $this->assertSame(1, $this->invoice->logs()->where('status', InvoiceLog::DELIVERY_REFUSED)->count());
        $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice), [], ['admin.show_invoices', 'admin.manage_invoices'])
            ->assertOk()->assertSee(__('admin.invoices.show.logs.statuses.delivery_refused'));
    }

    public function test_an_invoice_paid_while_the_team_removes_the_renewal_stays_paid_and_renews_the_service(): void
    {
        $expiresAt = $this->service->fresh()->expires_at;
        $paid = false;
        // The payment is confirmed right after the page has read the invoice of the service.
        DB::listen(function (QueryExecuted $query) use (&$paid) {
            if (! $paid && preg_match('/from `invoices` where `invoices`\.`id` = \? .*limit 1$/', $query->sql)) {
                $paid = true;
                Invoice::find($this->invoice->id)->complete();
            }
        });

        $this->performAdminAction('POST', route('admin.services.renew', $this->service))->assertRedirect();

        $this->assertTrue($paid);
        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertNotNull($this->invoice->items()->sole()->delivered_at);
        $this->assertEquals($expiresAt->addMonth(), $this->service->fresh()->expires_at);
        $this->assertNull($this->service->fresh()->invoice_id);
    }

    public static function closings(): array
    {
        return [
            'cancelled' => [fn (Invoice $invoice) => $invoice->cancel()],
            'cancelled by the customer' => [fn (Invoice $invoice) => $invoice->cancelUnpaid()],
            'deleted' => [fn (Invoice $invoice) => $invoice->deleteWithLines()],
            'left open for its payment' => [function (Invoice $invoice, Service $service) {
                $invoice->markPaymentInProgress('debit_1');
                $invoice->withdrawService($service);
            }],
        ];
    }

    #[DataProvider('closings')]
    public function test_an_invoice_releases_its_service_with_the_locks_of_a_renewal_in_the_same_order(\Closure $close): void
    {
        $order = ["services {$this->service->id}", "invoices {$this->invoice->id}"];
        $this->assertSame([$order], $this->locksOf(fn () => ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')));
        [$copy, $service] = [Invoice::find($this->invoice->id), $this->service->fresh()];

        $this->assertSame([$order], $this->locksOf(fn () => $close($copy, $service)));

        $this->assertNull($this->service->fresh()->invoice_id);
    }

    public static function departures(): array
    {
        return [
            'ended' => [fn (Service $service) => $service->invoice->withdrawService($service)],
            'added to another invoice' => [fn (Service $service, Invoice $draft) => $draft->addService($service)],
        ];
    }

    #[DataProvider('departures')]
    public function test_a_service_leaves_a_shared_invoice_with_the_locks_of_all_its_services_in_the_same_order(\Closure $leave): void
    {
        $leaving = $this->serviceOn($this->invoice);
        $draft = $this->draft();

        $locks = $this->locksOf(fn () => $leave($leaving, $draft));

        $this->assertSame([["services {$this->service->id}", "services {$leaving->id}", "invoices {$this->invoice->id}"]], $locks);
        $this->assertSame([$this->service->id], $this->invoice->fresh()->items->pluck('related_id')->all());
        $this->assertNotSame($this->invoice->id, $leaving->fresh()->invoice_id);
    }

    public function test_a_service_invoiced_meanwhile_leaves_that_invoice_with_the_locks_of_all_its_services_first(): void
    {
        $moving = $this->serviceOn($this->invoice);
        [$draft, $kept] = [$this->draft(), $this->renewableService()];
        $meanwhile = ServiceService::createRenewalInvoice($kept->fresh(), 'monthly');
        $this->onceAfter('select `invoice_id` from `services`', fn () => $meanwhile->addService($moving->fresh()));

        $locks = $this->locksOf(fn () => $draft->addService($moving->fresh()));

        $this->assertSame(["services {$moving->id}", "services {$kept->id}", "invoices {$meanwhile->id}"], end($locks));
        $this->assertSame([$kept->id], $meanwhile->fresh()->items->pluck('related_id')->all());
        $this->assertSame([$moving->id], $draft->fresh()->items->pluck('related_id')->all());
        $this->assertSame($draft->id, $moving->fresh()->invoice_id);
    }

    public function test_a_service_leaves_an_invoice_that_another_one_joins_meanwhile_with_the_locks_of_both_first(): void
    {
        [$draft, $joining] = [$this->draft(), $this->renewableService()];
        $this->onceAfter('select `service_id` from `service_renewals`', fn () => Invoice::find($this->invoice->id)->addService($joining->fresh()));

        $locks = $this->locksOf(fn () => $draft->addService($this->service->fresh()));

        $this->assertSame(["services {$this->service->id}", "services {$joining->id}", "invoices {$this->invoice->id}"], end($locks));
        $this->assertSame([$joining->id], $this->invoice->fresh()->items->pluck('related_id')->all());
        $this->assertSame([$this->invoice->id, $draft->id], [$joining->fresh()->invoice_id, $this->service->fresh()->invoice_id]);
    }

    public function test_a_service_that_changes_invoice_at_every_attempt_is_refused_with_a_message(): void
    {
        $draft = $this->draft();
        $others = [$this->invoice->id, $draft->id];
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads, $others) {
            if (str_starts_with($query->sql, 'select `invoice_id` from `services`')) {
                $this->assertLessThan(10, ++$reads, 'The attempts must be limited.');
                Service::whereKey($this->service->id)->toBase()->update(['invoice_id' => $others[$reads % 2]]);
            }
        });

        $refusal = rescue(fn () => $draft->addService($this->service->fresh()), fn (\Throwable $e) => $e, false);

        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('extensions.settings.processing_error'), $refusal->getMessage());
        $this->assertCount(0, $draft->fresh()->items);
        $this->assertSame([Invoice::STATUS_PENDING, 1], [$this->invoice->fresh()->status, $this->invoice->items()->count()]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_service_deleted_meanwhile_is_refused_with_a_message(bool $linked): void
    {
        $draft = $this->draft();
        Invoice::whereKey($this->invoice->id)->update(['status' => Invoice::STATUS_PAID]);
        $link = $linked ? $this->invoice->id : null;
        $this->service->fresh()->update(['invoice_id' => $link]);
        $added = $this->service->fresh();
        $this->service->fresh()->delete();
        $this->assertSame($link, Service::withTrashed()->find($added->id)->invoice_id);
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            if (str_starts_with($query->sql, 'select `invoice_id` from `services`')) {
                $this->assertLessThan(10, ++$reads, 'The attempts must be limited.');
            }
        });

        $refusal = rescue(fn () => $draft->addService($added), fn (\Throwable $e) => $e, false);

        $this->assertCount(0, $draft->fresh()->items);
        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('provisioning.services.not_found'), $refusal->getMessage());
        $this->assertSame($link, Service::withTrashed()->find($added->id)->invoice_id);
    }

    #[TestWith(['cancelled at once'])]
    #[TestWith(['cancelled at the end of the period'])]
    public function test_a_service_cancelled_meanwhile_is_refused_with_a_message(string $end): void
    {
        $draft = $this->draft();
        Invoice::whereKey($this->invoice->id)->update(['status' => Invoice::STATUS_PAID]);
        ServiceRenewals::where('invoice_id', $this->invoice->id)->update(['status' => ServiceRenewals::STATUS_PAID, 'renewed_at' => now()]);
        $this->onceAfter('select `invoice_id` from `services`', fn () => self::ends()[$end][0]($this->service->fresh()));

        $refusal = rescue(fn () => $draft->addService($this->service->fresh()), fn (\Throwable $e) => $e, false);

        $this->assertNotNull($this->service->fresh()->cancelled_at);
        $this->assertCount(0, $draft->fresh()->items);
        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('provisioning.admin.services.renewals.cancelled'), $refusal->getMessage());
        $this->assertSame($this->invoice->id, $this->service->fresh()->invoice_id);
    }

    private function draft(): Invoice
    {
        return InvoiceService::createFreshInvoice($this->customer->id, $this->invoice->currency, '');
    }

    /** What another request does right after this read. */
    private function onceAfter(string $read, \Closure $change): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $read, $change) {
            if (! $done && str_starts_with($query->sql, $read)) {
                $done = true;
                $change();
            }
        });
    }

    private function renewableService(): Service
    {
        $service = $this->createServiceModel($this->customer->id, 'active', ['monthly' => 25]);
        $service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)->startOfSecond()]);

        return $service;
    }

    private function serviceOn(Invoice $invoice): Service
    {
        $service = $this->renewableService();
        $invoice->addService($service->fresh());

        return $service->fresh();
    }

    /** The services and invoices locked by each transaction of this action, each at its first lock. Two actions that take them in the opposite order would stop one of both. */
    private function locksOf(\Closure $action): array
    {
        [$locks, $transaction] = [[], 0];
        // The transaction of the test itself is the first level.
        Event::listen(function (TransactionBeginning $event) use (&$transaction) {
            $transaction += $event->connection->transactionLevel() === 2 ? 1 : 0;
        });
        DB::listen(function (QueryExecuted $query) use (&$locks, &$transaction) {
            if (preg_match('/ from `(services|invoices)` where `\w+`\.`id` (?:= (\d+)|in \(([\d, ]+)\).* order by `id` asc).* for update/', $query->toRawSql(), $lock)) {
                $ids = array_map(intval(...), explode(',', $lock[3] ?? $lock[2]));
                sort($ids);
                $locks[$transaction] = array_merge($locks[$transaction] ?? [], array_map(fn (int $id) => "{$lock[1]} $id", $ids));
            }
        });
        $action();

        return array_values(array_unique(array_map(fn (array $taken) => array_values(array_unique($taken)), $locks), SORT_REGULAR));
    }

    public function test_a_service_is_released_before_its_cancelled_invoice_lets_a_renewal_in(): void
    {
        $linked = [];
        InvoiceItem::updated(function () use (&$linked) {
            $linked[] = Service::whereKey($this->service->id)->value('invoice_id');
        });

        Invoice::find($this->invoice->id)->cancel();

        $this->assertSame([null], $linked);
    }

    public function test_the_team_can_cancel_an_invoice_it_sees_as_paid(): void
    {
        $this->assertTrue(Invoice::find($this->invoice->id)->complete());

        Invoice::find($this->invoice->id)->cancel();

        $this->assertSame(Invoice::STATUS_CANCELLED, $this->invoice->fresh()->status);
    }

    public function test_an_invoice_is_cancelled_once(): void
    {
        Event::fake([InvoiceCancelled::class]);
        $sameTime = Invoice::find($this->invoice->id);

        Invoice::find($this->invoice->id)->cancel();
        $sameTime->cancel();

        $this->assertSame(Invoice::STATUS_CANCELLED, $sameTime->status);
        $this->assertSame(1, $sameTime->logs()->where('status', InvoiceLog::CANCEL_INVOICE)->count());
        Event::assertDispatchedTimes(InvoiceCancelled::class, 1);
    }
}
