<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** A service cancelled for the end of its period ends with the period that is paid, whatever came first. */
class CancelledServiceRenewalTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-03 08:00:00');
        Notification::fake();
        $this->service = $this->createServiceModel(Customer::factory()->create()->id);
        $this->service->update(['billing' => 'monthly', 'expires_at' => '2026-11-10 08:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_cancellation_during_the_debit_of_the_renewal_follows_the_paid_period(): void
    {
        $invoice = $this->renewalBeingDebited();
        $this->cancelAtTheEndOfThePeriod();

        Carbon::setTestNow('2026-11-07 08:00:00');
        $this->assertTrue(Invoice::find($invoice->id)->complete());
        $this->assertEnds(Service::STATUS_ACTIVE, '2026-12-10 08:00', '2026-12-10 08:00');

        $this->expireAt('2026-11-10 08:05:00');
        $this->assertEnds(Service::STATUS_ACTIVE, '2026-12-10 08:00', '2026-12-10 08:00');
        $this->expireAt('2026-12-10 08:05:00');
        $this->assertSame(Service::STATUS_CANCELLED, $this->service->fresh()->status);
    }

    public function test_a_renewal_paid_after_the_cancellation_moves_the_end_to_the_paid_period(): void
    {
        $this->cancelAtTheEndOfThePeriod();
        $this->assertTrue(ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->complete());
        $this->assertEnds(Service::STATUS_ACTIVE, '2026-12-10 08:00', '2026-12-10 08:00');

        $this->expireAt('2026-11-10 08:05:00');
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        $this->expireAt('2026-12-10 08:05:00');
        $this->assertSame(Service::STATUS_CANCELLED, $this->service->fresh()->status);
    }

    public function test_the_service_does_not_end_before_the_answer_of_the_bank(): void
    {
        $invoice = $this->renewalBeingDebited();
        $this->cancelAtTheEndOfThePeriod();

        // Unpaid until the bank answers: suspended as any other service, but neither ended nor removed.
        $this->expireAt('2026-11-10 08:05:00');
        $this->expireAt('2026-11-17 09:00:00');
        $this->assertEnds(Service::STATUS_SUSPENDED, '2026-11-10 08:00', '2026-11-10 08:00');

        $this->assertTrue(Invoice::find($invoice->id)->complete());
        $this->assertEnds(Service::STATUS_ACTIVE, '2026-12-10 08:00', '2026-12-10 08:00');
    }

    public function test_the_service_ends_as_planned_when_the_bank_refuses(): void
    {
        $invoice = $this->renewalBeingDebited();
        $this->cancelAtTheEndOfThePeriod();
        $this->expireAt('2026-11-10 08:05:00');
        $this->assertSame(Service::STATUS_SUSPENDED, $this->service->fresh()->status);

        Invoice::find($invoice->id)->clearPaymentInProgress('debit_1');
        $this->expireAt('2026-11-10 08:06:00');
        $this->assertSame(Service::STATUS_CANCELLED, $this->service->fresh()->status);
        $this->assertTrue((bool) $this->service->fresh()->is_cancelled);
    }

    public function test_a_debit_without_an_answer_does_not_keep_the_service_for_ever(): void
    {
        $this->renewalBeingDebited();
        $this->cancelAtTheEndOfThePeriod();
        $this->expireAt('2026-11-10 08:05:00');
        $this->assertFalse((bool) $this->service->fresh()->is_cancelled);

        $this->expireAt('2026-11-19 08:00:00');
        $this->assertContains($this->service->fresh()->status, [Service::STATUS_CANCELLED, Service::STATUS_EXPIRED]);
    }

    public function test_a_later_end_chosen_by_staff_and_an_unpaid_period_keep_their_date(): void
    {
        $this->service->update(['cancelled_at' => '2027-03-01 08:00:00', 'cancelled_reason' => 'Moving']);
        $this->service->fresh()->renew('monthly');
        $this->assertEnds(Service::STATUS_ACTIVE, '2026-12-10 08:00', '2027-03-01 08:00');

        $this->service->fresh()->update(['cancelled_at' => '2026-12-10 08:00:00']);
        $this->expireAt('2026-12-10 08:05:00');
        $this->assertSame(Service::STATUS_CANCELLED, $this->service->fresh()->status);
    }

    public function test_the_automatic_renewal_does_not_debit_a_period_that_is_already_being_paid(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        Subscription::createOrUpdateForService($this->service->fresh(), 'src_1')->update(['billing_day' => DB::selectOne('SELECT DAY(CURDATE()) AS day')->day]);
        $this->assertSame([$this->service->id], Service::getSubscriptionCanBeRenew()->modelKeys());

        // The invoice of an upgrade that also bills the next period, while the renewal itself is only pending.
        $upgrade = Invoice::factory()->create(['customer_id' => $this->service->customer_id, 'status' => Invoice::STATUS_PENDING]);
        $line = InvoiceItem::factory()->create(['invoice_id' => $upgrade->id, 'type' => 'renewal', 'related_id' => $this->service->id, 'data' => ['billing' => 'monthly']]);
        $this->assertSame([$this->service->id], Service::getSubscriptionCanBeRenew()->modelKeys());
        $upgrade->markPaymentInProgress('debit_1');
        $this->assertSame([], Service::getSubscriptionCanBeRenew()->modelKeys());

        // Only the prorata is being debited: the renewal is still to be paid.
        $line->updateQuietly(['type' => 'upgrade', 'related_id' => null]);
        $this->assertSame([$this->service->id], Service::getSubscriptionCanBeRenew()->modelKeys());
        $invoice->markPaymentInProgress('debit_2');
        $this->assertSame([], Service::getSubscriptionCanBeRenew()->modelKeys());
    }

    private function renewalBeingDebited(): Invoice
    {
        $invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $invoice->markPaymentInProgress('debit_1');

        return $invoice;
    }

    private function cancelAtTheEndOfThePeriod(): void
    {
        $service = $this->service->fresh();
        $this->assertTrue($service->cancel('No longer needed', $service->expires_at, false)->success);
    }

    private function expireAt(string $date): void
    {
        Carbon::setTestNow($date);
        $this->artisan('services:expire')->assertSuccessful();
    }

    private function assertEnds(string $status, string $expiresAt, string $cancelledAt): void
    {
        $service = $this->service->fresh();
        $this->assertSame([$status, $expiresAt, $cancelledAt], [$service->status, $service->expires_at->format('Y-m-d H:i'), $service->cancelled_at?->format('Y-m-d H:i')]);
    }
}
