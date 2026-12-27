<?php

namespace Tests\Feature\Services;

use App\Exceptions\WrongPaymentException;
use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\CancellationReasonSeeder;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CancelledServiceRenewalTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->startOfSecond());
        $this->seed([GatewaySeeder::class, CancellationReasonSeeder::class]);
        $this->customer = $this->createCustomerModel();
        $this->service = $this->createServiceModel($this->customer->id);
        $this->service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)]);
    }

    public static function cancellations(): array
    {
        return ['at once' => ['now'], 'at the end of the period' => ['end_of_period']];
    }

    #[DataProvider('cancellations')]
    public function test_a_service_cancelled_by_staff_is_not_renewed_by_its_customer_once_its_period_is_over(string $expiration): void
    {
        $this->cancelAsStaff($expiration);
        $this->runDailyTasksFor(5);
        $this->assertSame(Service::STATUS_SUSPENDED, $this->service->fresh()->status);

        $this->assertFalse($this->service->fresh()->canRenew());
        $this->actingAs($this->customer)->get(route('front.services.renew', ['service' => $this->service->uuid, 'gateway' => 'balance']))
            ->assertSessionHas('error', __('client.alerts.cannot_renew'));
        $this->assertSame(0, InvoiceItem::where('type', 'renewal')->count());
        $this->assertFalse($this->service->fresh()->canSubscribe());
    }

    #[DataProvider('cancellations')]
    public function test_a_renewal_paid_for_a_cancelled_service_is_told_to_the_staff_and_does_not_undo_its_cancellation(string $expiration): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->cancelAsStaff($expiration);
        $this->runDailyTasksFor(5);
        $cancelledAt = $this->service->fresh()->cancelled_at;
        Log::spy();

        $invoice->fresh()->complete(false, allowClosed: true);

        $stored = $this->service->fresh();
        $this->assertNotSame(Service::STATUS_ACTIVE, $stored->status);
        $this->assertEquals($cancelledAt, $stored->cancelled_at);
        $this->assertTrue($stored->expires_at->isFuture());
        $this->assertEquals([['service_id' => $stored->id, 'service' => $stored->name]], $this->journal($invoice, 'cancelled_service_renewed'));
        $this->assertTrue(Lang::has('admin.invoices.show.logs.statuses.cancelled_service_renewed', 'fr'));
        Log::shouldHaveReceived('warning')->with('A renewal was paid for a cancelled service', ['invoice_id' => $invoice->id, 'service_id' => $stored->id])->once();
    }

    public function test_a_renewal_delivered_by_staff_for_a_cancelled_service_is_told_too(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->cancelAsStaff('now');
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID]);
        InvoiceItem::where('invoice_id', $invoice->id)->update(['cancelled_at' => null]);

        $this->assertTrue($invoice->fresh()->items->first()->tryDeliver());

        $this->assertCount(1, $this->journal($invoice, 'cancelled_service_renewed'));
    }

    public function test_the_renewal_of_a_service_in_use_adds_nothing_to_the_journal(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');

        $invoice->fresh()->complete();

        $this->assertNotNull($invoice->fresh()->items->first()->delivered_at);
        $this->assertSame([], $this->journal($invoice, 'cancelled_service_renewed'));
    }

    #[DataProvider('cancellations')]
    public function test_cancelling_a_service_closes_its_unpaid_renewal_and_gives_its_instalment_back(string $expiration): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        Setting::updateSettings(['store_currency' => $invoice->currency]);
        $before = (float) $this->customer->fresh()->balance;
        $invoice->fresh()->addBalance(4);
        $this->assertSame($before - 4, (float) $this->customer->fresh()->balance);

        $this->cancelAsStaff($expiration);

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertSame($before, (float) $this->customer->fresh()->balance);
        $this->assertNull($this->service->fresh()->invoice_id);
    }

    public static function cancellationsWrittenOnTheService(): array
    {
        return [
            'state chosen' => [['status' => Service::STATUS_CANCELLED]],
            'date in the future' => [['cancelled_at' => '+2 days']],
            'date in the past' => [['cancelled_at' => '-2 days', 'status' => Service::STATUS_CANCELLED]],
        ];
    }

    #[DataProvider('cancellationsWrittenOnTheService')]
    public function test_a_cancellation_written_on_the_service_closes_every_renewal_still_to_pay(array $attributes): void
    {
        isset($attributes['cancelled_at']) && $attributes['cancelled_at'] = now()->modify($attributes['cancelled_at']);
        $pending = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $failed = $this->renewalInvoice(Invoice::STATUS_FAILED, $this->service);
        $paid = $this->renewalInvoice(Invoice::STATUS_PAID, $this->service);
        $other = $this->renewalInvoice(Invoice::STATUS_PENDING, $this->createServiceModel($this->customer->id));

        $this->service->fresh()->update($attributes);

        $this->assertNotNull($this->service->fresh()->cancelled_at);
        $this->assertSame(
            [Invoice::STATUS_CANCELLED, Invoice::STATUS_CANCELLED, Invoice::STATUS_PAID, Invoice::STATUS_PENDING],
            array_map(fn (Invoice $invoice) => $invoice->fresh()->status, [$pending, $failed, $paid, $other])
        );
    }

    public function test_a_payment_confirmed_after_the_cancellation_is_recorded_once_to_be_given_back(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->cancelAsStaff('now');
        $expiresAt = $this->service->fresh()->expires_at;

        foreach (['pi_late', 'pi_late', 'pi_other'] as $reference) {
            $late = $invoice->fresh();
            $late->update(['external_id' => $reference, 'paymethod' => 'stripe']);
            $late->complete();
        }
        $this->assertFalse($invoice->fresh()->recordPartialPayment('pi_part', 3, 'stripe'));
        $this->assertFalse($invoice->fresh()->recordPartialPayment('pi_part', 3, 'stripe'));

        $total = number_format((float) $invoice->total, 2).' '.$invoice->currency;
        $this->assertEquals([
            ['gateway' => 'stripe', 'external_id' => 'pi_late', 'amount' => $total], ['gateway' => 'stripe', 'external_id' => 'pi_other', 'amount' => $total],
            ['gateway' => 'stripe', 'external_id' => 'pi_part', 'amount' => '3.00 '.$invoice->currency],
        ], $this->journal($invoice, InvoiceLog::EXTRA_PAYMENT));
        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertEquals($expiresAt, $this->service->fresh()->expires_at);
    }

    #[TestWith([Invoice::STATUS_CANCELLED, null, false])]
    #[TestWith([Invoice::STATUS_CANCELLED, 'pi_first', true])]
    #[TestWith([Invoice::STATUS_REFUNDED, 'pi_first', false])]
    public function test_a_closed_invoice_records_no_payment_without_a_reference_or_known_already(string $status, ?string $reference, bool $paidBefore): void
    {
        $invoice = $this->renewalInvoice($status, $this->service);
        $invoice->forceFill(['external_id' => $reference])->saveQuietly();
        $paidBefore && InvoiceLog::log($invoice, InvoiceLog::PAID_INVOICE, ['external_id' => $reference]);

        $invoice->fresh()->complete();

        $this->assertSame([], $this->journal($invoice, InvoiceLog::EXTRA_PAYMENT));
    }

    public function test_a_cancelled_service_is_not_added_to_an_invoice(): void
    {
        $draft = $this->renewalInvoice(Invoice::STATUS_DRAFT, $this->createServiceModel($this->customer->id));
        $this->cancelAsStaff('end_of_period');

        try {
            $draft->fresh()->addService($this->service->fresh());
            $this->fail('A cancelled service was invoiced');
        } catch (WrongPaymentException $e) {
            $this->assertSame(__('provisioning.admin.services.renewals.cancelled'), $e->getMessage());
        }
        $this->assertNull($this->service->fresh()->invoice_id);
    }

    public function test_the_subscription_of_a_cancelled_service_is_not_collected(): void
    {
        $invoice = $this->renewalInvoice(Invoice::STATUS_PENDING, $this->service);
        $this->service->forceFill(['invoice_id' => $invoice->id])->saveQuietly();
        Subscription::create(['customer_id' => $this->customer->id, 'service_id' => $this->service->id, 'state' => 'active', 'payment_method_id' => 'card', 'billing_day' => DB::scalar('select day(curdate())')]);
        $this->assertCount(1, Service::getSubscriptionCanBeRenew());

        $this->service->forceFill(['cancelled_at' => now()->addDay()])->saveQuietly();

        $this->assertCount(0, Service::getSubscriptionCanBeRenew());
    }

    #[DataProvider('cancellations')]
    public function test_the_customer_is_told_once_that_a_cancelled_service_is_suspended(string $expiration): void
    {
        $this->cancelAsStaff($expiration);
        $this->runDailyTasksFor(7);

        Notification::assertSentToTimes($this->customer, ServiceSuspendedEmail::class, 1);
    }

    public function test_a_planned_cancellation_is_undone_before_the_service_is_renewed(): void
    {
        $this->cancelAsStaff('end_of_period');
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        $this->assertFalse($this->service->fresh()->canRenew());

        ServiceService::changeServiceStatus(Request::create('/', 'POST'), $this->service->fresh(), 'cancel');

        $this->assertNull($this->service->fresh()->cancelled_at);
        $this->assertTrue($this->service->fresh()->canRenew());
    }

    public function test_staff_restore_a_cancelled_service_before_they_invoice_its_renewal(): void
    {
        $this->cancelAsStaff('now');
        try {
            ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
            $this->fail('A cancelled service was invoiced');
        } catch (WrongPaymentException $e) {
            $this->assertSame(__('provisioning.admin.services.renewals.cancelled'), $e->getMessage());
        }
        $this->assertSame(0, InvoiceItem::where('type', 'renewal')->count());

        ServiceService::changeServiceStatus(Request::create('/', 'POST'), $this->service->fresh(), 'cancel');
        ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $this->assertSame(1, InvoiceItem::where('type', 'renewal')->count());
    }

    private function renewalInvoice(string $status, Service $service): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => $status]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'renewal', 'related_id' => $service->id]);

        return $invoice;
    }

    private function journal(Invoice $invoice, string $status): array
    {
        return InvoiceLog::where('invoice_id', $invoice->id)->where('status', $status)->orderBy('id')->get()->pluck('context')->all();
    }

    private function cancelAsStaff(string $expiration): void
    {
        $this->performAdminAction('POST', route('admin.services.action', ['service' => $this->service, 'action' => 'cancel']), [
            'reason' => CancellationReason::first()->id, 'expiration' => $expiration,
        ])->assertSessionHas('success');
        $this->assertNotNull($this->service->fresh()->cancelled_at);
        Auth::shouldUse('web');
    }

    private function runDailyTasksFor(int $days): void
    {
        for ($day = 0; $day < $days; $day++) {
            $this->artisan('services:expire');
            $this->travelTo(now()->addDay());
        }
    }
}
