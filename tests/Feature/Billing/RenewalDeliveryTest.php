<?php

namespace Tests\Feature\Billing;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Events\Core\Invoice\InvoiceCompleted;
use App\Events\Core\Service\ServiceRenewed;
use App\Events\Core\Service\ServiceUnsuspended;
use App\Mail\Invoice\InvoicePaidEmail;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

/** One payment renews a service for one period, and its history shows that period as paid. */
class RenewalDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private RecordingServerType $server;

    private Service $service;

    /** @var list<string> start and end of the period that each event announces */
    private array $announced = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->travelTo('2027-03-10 12:00:00');
        $this->server = new class extends RecordingServerType
        {
            /** @var list<array{string, int}> */
            public array $calls = [];

            public ?\Throwable $unsuspendFailure = null;

            public ?\Closure $whileSuspending = null;

            public ?\Closure $whileRenewing = null;

            public function onRenew(Service $service): ServiceStateChangeDTO
            {
                $this->calls[] = ['renew', DB::transactionLevel()];

                $result = parent::onRenew($service);
                $this->whileRenewing?->__invoke();

                return $result;
            }

            public function unsuspendAccount(Service $service): ServiceStateChangeDTO
            {
                $this->calls[] = ['unsuspend', DB::transactionLevel()];
                if ($this->unsuspendFailure !== null) {
                    throw $this->unsuspendFailure;
                }

                return parent::unsuspendAccount($service);
            }

            public function suspendAccount(Service $service): ServiceStateChangeDTO
            {
                $this->calls[] = ['suspend', DB::transactionLevel()];
                $this->whileSuspending?->__invoke();

                return parent::suspendAccount($service);
            }
        };
        app('extension')->addProductType(new RecordingProductType($this->server));
        Event::listen(ServiceRenewed::class, function (ServiceRenewed $event) {
            $this->announced[] = $event->service->last_expires_at->toDateString().' '.$event->service->expires_at->toDateString();
        });
        $this->service = $this->renewableService();
    }

    #[DataProvider('interruptions')]
    public function test_a_delivery_that_is_interrupted_writes_nothing_and_is_done_once_by_the_next_run(string $statement, bool $atPayment): void
    {
        $option = $this->service->configoptions()->create(['config_option_id' => $this->createOptionModel()->id, 'key' => 'key', 'value' => 'a', 'quantity' => 1, 'expires_at' => $this->service->expires_at]);
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        if (! $atPayment) {
            $this->markAsPaid($invoice);
        }
        $interrupted = $this->interruptOnce($statement);

        $atPayment ? rescue(fn () => $invoice->fresh()->complete(), report: false) : $this->deliverLater();

        $this->assertTrue($interrupted->done, 'the delivery met the interruption');
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $stored = $this->service->fresh();
        $this->assertSame('2027-04-10', $stored->expires_at->toDateString(), 'the service is not extended by a delivery that failed');
        $this->assertSame(0, (int) $stored->renewals);
        $this->assertSame($invoice->id, $stored->invoice_id);
        $this->assertSame('2027-04-10', $option->fresh()->expires_at->toDateString());
        $this->assertNull($this->lineOf($invoice)->delivered_at);
        $this->assertNull($this->periodOf($invoice)->renewed_at);
        $this->assertSame([], $this->server->renewed, 'the server is told of a renewal once it is stored');
        $this->assertSame(0, ActionLog::where('action', ActionLog::SERVICE_RENEWED)->count());

        $this->deliverLater();
        $this->deliverLater();

        $this->assertRenewedOnce($invoice);
        $this->assertSame('2027-05-10', $option->fresh()->expires_at->toDateString());
    }

    public static function interruptions(): array
    {
        $cases = [];
        foreach ([
            'new end date' => '/^update `services` set .*`expires_at` = /',
            'end date of an option' => '/^update `config_options_services`/',
            'history of the service' => '/^insert into `action_logs`.*service_renewed/',
            'delivered line' => '/^update `invoice_items` set `delivered_at`/',
            'paid period' => '/^update `service_renewals`/',
        ] as $step => $statement) {
            $cases[$step.', at the payment'] = [$statement, true];
            $cases[$step.', by the scheduled task'] = [$statement, false];
        }

        return $cases;
    }

    #[DataProvider('deliveries')]
    public function test_a_paid_period_is_shown_as_paid_and_leaves_room_for_the_next_one(bool $atPayment): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $atPayment ? $invoice->fresh()->complete() : $this->deliverAfterPayment($invoice);

        $this->assertRenewedOnce($invoice);
        $next = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->assertNotSame($invoice->id, $next->id);
        $this->assertSame(ServiceRenewals::STATUS_PENDING, $this->periodOf($next)->status);
    }

    public static function deliveries(): array
    {
        return ['at the payment' => [true], 'by the scheduled task' => [false]];
    }

    /** Another renewal asked between the payment and the delivery closes the periods that were waiting. */
    public function test_a_period_paid_is_shown_even_when_another_renewal_was_asked_before_its_delivery(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->markAsPaid($invoice);
        $other = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->assertNotSame($invoice->id, $other->id);

        $this->deliverLater();

        $this->assertRenewedOnce($invoice);
        $this->assertSame(Invoice::STATUS_CANCELLED, $other->fresh()->status);
        $this->assertNull($this->periodOf($other)?->renewed_at);
    }

    public function test_each_service_of_an_invoice_has_its_own_paid_period(): void
    {
        $second = $this->renewableService();
        $invoice = Invoice::factory()->create(['customer_id' => $second->customer_id, 'status' => Invoice::STATUS_DRAFT, 'currency' => 'USD']);
        foreach ([$this->service, $second] as $service) {
            ServiceService::createRenewalInvoice($service, 'monthly', InvoiceService::APPEND_SERVICE, $invoice->id);
        }
        $this->markAsPaid($invoice);

        $this->lineOf($invoice)->tryDeliver();

        $this->assertNotNull($this->periodOf($invoice)->renewed_at);
        $waiting = $second->serviceRenewals()->sole();
        $this->assertNull($waiting->renewed_at, 'the period of a service that is not delivered yet is not shown as paid');
        $this->assertSame(ServiceRenewals::STATUS_PENDING, $waiting->status);
    }

    /** The scheduled task and a member of the team can hold a copy of the line read before another delivery. */
    public function test_a_line_delivered_since_it_was_read_does_not_renew_again(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->markAsPaid($invoice);
        $outdated = $this->lineOf($invoice);
        $line = $this->lineOf($invoice);

        $this->assertTrue($line->tryDeliver());
        $this->assertNotNull($line->delivered_at, 'the line that was delivered knows it');
        $calls = $this->server->calls;
        $this->assertTrue($outdated->tryDeliver());

        $this->assertRenewedOnce($invoice);
        $this->assertSame($calls, $this->server->calls, 'the server is not called again');
    }

    public function test_a_line_already_delivered_leaves_the_next_renewal_invoice_open(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->deliverAfterPayment($invoice);
        $next = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');

        $this->performAdminAction('POST', route('admin.invoices.deliver', ['invoice' => $invoice, 'invoiceItem' => $this->lineOf($invoice)]))
            ->assertSessionHas('success', __('admin.invoices.deliveredsuccess'));

        $this->assertSame(Invoice::STATUS_PENDING, $next->fresh()->status);
        $this->assertSame(ServiceRenewals::STATUS_PENDING, $this->periodOf($next)?->status);
        $this->assertRenewedOnce($invoice, $next);
    }

    /** The line is checked again once it is held: another delivery can end while this one waits. */
    public function test_a_line_delivered_while_this_delivery_waits_does_not_renew_again(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->markAsPaid($invoice);
        $line = $this->lineOf($invoice);
        $meanwhile = $this->beforeOnce('/^select `id` from `services` where .* limit 1 for update /', fn () => $this->lineOf($invoice)->tryDeliver());

        $this->assertTrue($line->tryDeliver());

        $this->assertTrue($meanwhile->done);
        $this->assertRenewedOnce($invoice);
    }

    public function test_two_periods_paid_on_two_invoices_are_both_added(): void
    {
        $first = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->markAsPaid($first);
        $second = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->markAsPaid($second);
        $line = $this->lineOf($first);
        $meanwhile = $this->beforeOnce('/^select `id` from `services` where .* limit 1 for update /', fn () => $this->lineOf($second)->tryDeliver());

        $line->tryDeliver();

        $this->assertTrue($meanwhile->done);
        $this->assertSame('2027-06-10', $this->service->fresh()->expires_at->toDateString());
        $this->assertSame(2, (int) $this->service->fresh()->renewals);
    }

    public function test_the_server_is_called_outside_the_transaction_of_the_renewal(): void
    {
        $this->service->forceFill(['status' => Service::STATUS_SUSPENDED, 'suspended_at' => now(), 'suspend_reason' => Service::SUSPEND_REASON_EXPIRED])->saveQuietly();
        $outside = DB::transactionLevel();

        $this->deliverAfterPayment(ServiceService::createRenewalInvoice($this->service, 'monthly'));

        $this->assertSame([['unsuspend', $outside], ['renew', $outside]], $this->server->calls);
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        $this->assertNull($this->service->fresh()->suspended_at);
    }

    /** Paid but still closed would be lost for the customer: the whole delivery is left to the next run. */
    public function test_a_service_whose_reopening_raises_an_error_is_renewed_and_reopened_by_the_next_run(): void
    {
        $this->service->forceFill(['status' => Service::STATUS_SUSPENDED, 'suspended_at' => now(), 'suspend_reason' => Service::SUSPEND_REASON_EXPIRED])->saveQuietly();
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->server->unsuspendFailure = new \TypeError('server type error');
        $this->deliverAfterPayment($invoice);
        $this->assertSame(0, (int) $this->service->fresh()->renewals);
        $this->assertNull($this->lineOf($invoice)->delivered_at);
        $this->server->unsuspendFailure = null;

        $this->deliverLater();

        $this->assertRenewedOnce($invoice);
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
    }

    public function test_a_reopening_that_fails_is_told_to_the_team_and_the_paid_period_is_kept(): void
    {
        $this->service->forceFill(['status' => Service::STATUS_SUSPENDED, 'suspended_at' => now(), 'suspend_reason' => Service::SUSPEND_REASON_EXPIRED])->saveQuietly();
        $this->server->unsuspendFailure = new \RuntimeException('Server down');
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $this->deliverAfterPayment($invoice);

        $this->assertRenewedOnce($invoice);
        $this->assertSame(Service::STATUS_SUSPENDED, $this->service->fresh()->status);
        $this->assertSame('Server down', $this->service->fresh()->delivery_errors);
        $this->assertSame(['unsuspend', 'renew'], array_column($this->server->calls, 0), 'a server that is down is asked once');
    }

    public function test_a_renewed_service_is_open_when_the_expiry_task_runs_during_its_delivery(): void
    {
        $invoice = $this->renewalOfAnOverdueService();
        $during = $this->onceReopened(fn () => $this->artisan('services:expire'));

        $this->deliverAfterPayment($invoice);

        $this->assertTrue($during->done);
        $this->assertOpenUntil('2027-04-08');
        $this->assertSame(['unsuspend', 'suspend', 'unsuspend', 'renew'], array_column($this->server->calls, 0));
    }

    /** The server can answer the expiry task once the payment is delivered. */
    public function test_a_service_renewed_while_the_expiry_task_suspends_it_is_open(): void
    {
        $invoice = $this->renewalOfAnOverdueService();
        $this->service->forceFill(['status' => Service::STATUS_ACTIVE, 'suspended_at' => null, 'suspend_reason' => null])->saveQuietly();
        $this->markAsPaid($invoice);
        $this->server->whileSuspending = fn () => $this->lineOf($invoice)->tryDeliver();

        $this->artisan('services:expire');

        $this->assertOpenUntil('2027-04-08');
        $this->assertSame('unsuspend', last($this->server->calls)[0], 'the server opens the account last');
    }

    public function test_a_service_suspended_by_the_team_during_its_renewal_stays_suspended(): void
    {
        $invoice = $this->renewalOfAnOverdueService();
        $during = $this->onceReopened(fn (Service $service) => $service->suspend('Abuse'));

        $this->deliverAfterPayment($invoice);

        $this->assertTrue($during->done);
        $service = $this->service->fresh();
        $this->assertSame(['2027-04-08', Service::STATUS_SUSPENDED, 'Abuse'], [$service->expires_at->toDateString(), $service->status, $service->suspend_reason]);
        $this->assertSame(['unsuspend', 'suspend', 'renew'], array_column($this->server->calls, 0));
    }

    /** The same copy can be delivered again: it does not take itself for delivered. */
    public function test_a_line_whose_delivery_failed_still_waits_for_it(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->markAsPaid($invoice);
        $line = $this->lineOf($invoice);
        $this->interruptOnce('/^update `service_renewals`/');

        $this->assertSame('The table is full', rescue(fn () => $line->tryDeliver(), fn (\Throwable $e) => $e->getMessage(), false));
        $this->assertNull($line->delivered_at);
        $this->assertTrue($line->tryDeliver());

        $this->assertRenewedOnce($invoice);
    }

    public function test_two_periods_sold_on_one_invoice_are_both_shown(): void
    {
        $invoice = Invoice::factory()->create(['customer_id' => $this->service->customer_id, 'status' => Invoice::STATUS_DRAFT, 'currency' => 'USD']);
        foreach ([1, 2] as $period) {
            ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly', InvoiceService::APPEND_SERVICE, $invoice->id);
        }

        $this->deliverAfterPayment($invoice);

        $this->assertSame('2027-06-10', $this->service->fresh()->expires_at->toDateString());
        $this->assertSame([ServiceRenewals::STATUS_PAID, ServiceRenewals::STATUS_PAID], $this->service->serviceRenewals()->whereNotNull('renewed_at')->pluck('status')->all());
    }

    /** A line taken off a draft then added again leaves the row of its first period behind. */
    public function test_one_payment_shows_one_period_when_an_older_one_was_closed_on_the_same_invoice(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $closed = $this->periodOf($invoice)->replicate(['pending_lock_key'])->fill(['status' => ServiceRenewals::STATUS_CANCELLED]);
        $closed->save();
        $closed->delete();

        $this->deliverAfterPayment($invoice);

        $this->assertRenewedOnce($invoice);
        $this->assertSame(1, $this->service->serviceRenewals()->count());
        $this->assertNull(ServiceRenewals::withTrashed()->find($closed->id)->renewed_at);
    }

    /** The end date is reached first by the payment: an overdue period that stays overdue does not reopen the service. */
    public function test_a_service_still_overdue_after_its_renewal_stays_suspended(): void
    {
        $this->service->forceFill(['expires_at' => '2027-01-10 12:00:00', 'status' => Service::STATUS_SUSPENDED, 'suspended_at' => now(), 'suspend_reason' => Service::SUSPEND_REASON_EXPIRED])->saveQuietly();

        $this->deliverAfterPayment(ServiceService::createRenewalInvoice($this->service, 'monthly'));

        $this->assertSame('2027-02-10', $this->service->fresh()->expires_at->toDateString());
        $this->assertSame(Service::STATUS_SUSPENDED, $this->service->fresh()->status);
        $this->assertSame(['renew'], array_column($this->server->calls, 0));
    }

    public function test_a_renewal_refused_by_the_server_stays_delivered_and_due_there(): void
    {
        $this->server->renewRefusal = new \RuntimeException('Server down');
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $this->deliverAfterPayment($invoice);
        $this->deliverLater();

        $this->assertRenewedOnce($invoice);
        $this->runRenewalsTaskLater();
        $kept = $this->service->fresh()->refusedServerRenewal();
        $this->assertSame([['monthly'], 'Server down'], [$kept['billings'], $kept['message']]);
    }

    public function test_a_renewal_that_the_server_never_answered_is_shown_to_the_team_and_can_be_sent_again(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->markAsPaid($invoice);
        $this->server->whileRenewing = fn () => \Fiber::suspend();
        // Never resumed, like a process stopped during the call.
        $delivery = new \Fiber(fn () => $this->lineOf($invoice)->tryDeliver());
        $delivery->start();
        $this->server->whileRenewing = null;

        $this->artisan('services:renewals');
        $this->assertNull($this->service->fresh()->refusedServerRenewal(), 'nothing is shown while the answer can still come');
        $this->assertSame(0, Service::countRefusedServerRenewals());

        $this->runRenewalsTaskLater();
        $this->runRenewalsTaskLater();
        $this->deliverLater();

        $this->assertRenewedOnce($invoice);
        $this->assertSame(1, Service::countRefusedServerRenewals());
        $kept = $this->service->fresh()->refusedServerRenewal();
        $this->assertSame([['monthly'], __('provisioning.admin.services.renewals.refused.unanswered')], [$kept['billings'], $kept['message']]);

        $this->performAdminAction('POST', route('admin.services.retry_renewal', $this->service))->assertSessionHas('success');
        $this->assertSame([$this->server->renewed[0], $this->server->renewed[0]], $this->server->renewed, 'same billing cycle, same end date, same counter');
        $this->runRenewalsTaskLater();
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
    }

    /** The customer pays by hand the invoice that the subscription could not pay. */
    public function test_a_paid_renewal_clears_the_refused_tries_of_the_subscription(): void
    {
        $keys = ['renewal_error', 'renewal_tries', 'renewal_last_try'];
        foreach ($keys as $key) {
            $this->service->attachMetadata($key, '2');
        }
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');

        $this->assertTrue($invoice->fresh()->complete());

        $this->assertRenewedOnce($invoice);
        $this->assertSame([], $this->service->metadata()->whereIn('key', $keys)->pluck('key')->all());
    }

    public function test_nothing_stays_due_at_a_server_that_answered(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service, 'monthly');
        $this->deliverAfterPayment($invoice);

        $this->runRenewalsTaskLater();

        $this->assertRenewedOnce($invoice);
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
    }

    /** The payment is settled: one line that waits for its delivery holds back neither the other lines nor the customer. */
    #[DataProvider('failures')]
    public function test_a_payment_goes_on_when_one_of_its_lines_cannot_be_delivered_yet(\Throwable $failure): void
    {
        Exceptions::fake();
        $second = $this->renewableService();
        $invoice = Invoice::factory()->create(['customer_id' => $second->customer_id, 'status' => Invoice::STATUS_DRAFT, 'currency' => 'USD']);
        foreach ([$this->service, $second] as $service) {
            ServiceService::createRenewalInvoice($service, 'monthly', InvoiceService::APPEND_SERVICE, $invoice->id);
        }
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PENDING]);
        $next = 0;
        Event::listen(InvoiceCompleted::class, function () use (&$next) {
            $next++;
        });
        $this->beforeOnce('/^update `service_renewals`/', fn () => throw $failure);

        $paid = rescue(fn () => $invoice->fresh()->complete(), fn (\Throwable $e) => $e->getMessage(), false);

        $this->assertTrue($paid, 'the payment is accepted');
        $this->assertNull($this->lineOf($invoice)->delivered_at);
        $this->assertSame('2027-04-10', $this->service->fresh()->expires_at->toDateString());
        $this->assertSame('2027-05-10', $second->fresh()->expires_at->toDateString(), 'the next line is delivered');
        Notification::assertSentToTimes($second->customer, InvoicePaidEmail::class, 1);
        $this->assertSame(1, $next, 'the other listeners of the payment run');
        Exceptions::assertReported($failure::class);
        Exceptions::assertReportedCount(1);

        $this->deliverLater();
        $this->deliverLater();

        foreach ([$this->service, $second] as $service) {
            $this->assertSame(['2027-05-10', 1], [$service->fresh()->expires_at->toDateString(), (int) $service->fresh()->renewals]);
        }
        $this->assertNotNull($this->lineOf($invoice)->delivered_at);
        $this->assertSame(ServiceRenewals::STATUS_PAID, $this->periodOf($invoice)->status);
    }

    public static function failures(): array
    {
        return ['exception' => [new \RuntimeException('The table is full')], 'error' => [new \TypeError('renewal type error')]];
    }

    /** Periods renewed by an earlier version can still be waiting. */
    public function test_a_period_renewed_earlier_and_left_waiting_is_settled_when_the_next_invoice_is_created(): void
    {
        $invoice = $this->renewedAndLeftWaiting($this->service);

        $next = rescue(fn () => ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly'), fn (\Throwable $e) => $e::class, false);

        $this->assertInstanceOf(Invoice::class, $next);
        $periods = $this->service->serviceRenewals()->orderBy('id')->get();
        $this->assertSame([[$invoice->id, ServiceRenewals::STATUS_PAID], [$next->id, ServiceRenewals::STATUS_PENDING]], $periods->map(fn ($period) => [$period->invoice_id, $period->status])->all());
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
    }

    public function test_only_the_renewed_periods_of_the_billed_service_are_settled(): void
    {
        $other = $this->renewableService();
        $this->renewedAndLeftWaiting($other);
        ServiceService::createRenewalInvoice($this->service, 'monthly');

        ServiceRenewals::settleRenewedFor($this->service);

        $this->assertSame([ServiceRenewals::STATUS_PENDING, ServiceRenewals::STATUS_PENDING], ServiceRenewals::pluck('status')->all());
    }

    public function test_a_period_closed_since_it_was_read_is_not_settled(): void
    {
        $this->renewedAndLeftWaiting($this->service);
        $closed = $this->beforeOnce('/^update `service_renewals` set `status`/', fn () => $this->service->serviceRenewals()->update(['status' => ServiceRenewals::STATUS_CANCELLED]));

        ServiceRenewals::settleRenewedFor($this->service);

        $this->assertTrue($closed->done);
        $this->assertSame(ServiceRenewals::STATUS_CANCELLED, $this->service->serviceRenewals()->sole()->status);
    }

    private function renewalOfAnOverdueService(): Invoice
    {
        $this->service->forceFill(['expires_at' => '2027-03-08 12:00:00', 'status' => Service::STATUS_SUSPENDED, 'suspended_at' => now(), 'suspend_reason' => Service::SUSPEND_REASON_EXPIRED])->saveQuietly();

        return ServiceService::createRenewalInvoice($this->service, 'monthly');
    }

    /** What another process does as soon as the delivery has reopened the service. */
    private function onceReopened(\Closure $callback): object
    {
        $state = (object) ['done' => false];
        Event::listen(ServiceUnsuspended::class, function (ServiceUnsuspended $event) use ($callback, $state) {
            if (! $state->done) {
                $state->done = true;
                $callback($event->service->fresh());
            }
        });

        return $state;
    }

    private function assertOpenUntil(string $end): void
    {
        $service = $this->service->fresh();
        $this->assertSame([$end, 1], [$service->expires_at->toDateString(), (int) $service->renewals]);
        $this->assertSame([Service::STATUS_ACTIVE, null, null], [$service->status, $service->suspended_at?->toDateString(), $service->suspend_reason]);
        $this->artisan('services:expire');
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
    }

    private function renewedAndLeftWaiting(Service $service): Invoice
    {
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        $this->deliverAfterPayment($invoice);
        $service->serviceRenewals()->update(['status' => ServiceRenewals::STATUS_PENDING]);

        return $invoice;
    }

    private function renewableService(): Service
    {
        $service = $this->createServiceModel($this->service->customer_id ?? $this->createCustomerModel()->id);
        $service->forceFill(['type' => RecordingServerType::UUID, 'billing' => 'monthly', 'expires_at' => '2027-04-10 12:00:00'])->saveQuietly();

        return $service->fresh();
    }

    private function assertRenewedOnce(Invoice $invoice, ?Invoice $next = null): void
    {
        $service = $this->service->fresh();
        $this->assertSame('2027-05-10', $service->expires_at->toDateString(), 'one payment gives one period');
        $this->assertSame(1, (int) $service->renewals);
        $this->assertSame($next?->id, $service->invoice_id);
        $this->assertNotNull($this->lineOf($invoice)->delivered_at);
        $period = $this->periodOf($invoice);
        $this->assertNotNull($period?->renewed_at, 'the history of the service shows the period');
        $this->assertSame(ServiceRenewals::STATUS_PAID, $period->status);
        $this->assertCount(1, $this->server->renewed, 'the server is told of the renewal once');
        $this->assertSame(['2027-04-10 2027-05-10'], $this->announced);
        $this->assertSame(1, ActionLog::where('action', ActionLog::SERVICE_RENEWED)->count());
    }

    private function lineOf(Invoice $invoice): InvoiceItem
    {
        return InvoiceItem::where('invoice_id', $invoice->id)->where('type', 'renewal')->where('related_id', $this->service->id)->sole();
    }

    private function periodOf(Invoice $invoice): ?ServiceRenewals
    {
        return ServiceRenewals::where('invoice_id', $invoice->id)->where('service_id', $this->service->id)->first();
    }

    private function markAsPaid(Invoice $invoice): void
    {
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
    }

    private function deliverAfterPayment(Invoice $invoice): void
    {
        $this->markAsPaid($invoice);
        $this->deliverLater();
    }

    private function deliverLater(): void
    {
        $this->travel(3)->minutes();
        $this->artisan('invoices:delivery');
    }

    private function runRenewalsTaskLater(): void
    {
        $this->travel(3)->hours();
        $this->artisan('services:renewals');
    }

    private function interruptOnce(string $statement): object
    {
        return $this->beforeOnce($statement, fn () => throw new \RuntimeException('The table is full'));
    }

    private function beforeOnce(string $statement, \Closure $callback): object
    {
        $state = (object) ['done' => false];
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($statement, $callback, $state) {
            if (! $state->done && preg_match($statement, $query.' '.json_encode($bindings))) {
                $state->done = true;
                $callback();
            }
        });

        return $state;
    }
}
