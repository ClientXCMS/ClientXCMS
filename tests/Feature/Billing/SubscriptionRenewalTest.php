<?php

namespace Tests\Feature\Billing;

use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionLog;
use App\Models\Provisioning\Service;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\ScriptedGatewayType;
use Tests\TestCase;

/** A service is renewed by its subscription while it has one, once for each period. */
class SubscriptionRenewalTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        app(PaymentTypeService::class)->add(ScriptedGatewayType::UUID, ScriptedGatewayType::class);
        $this->createGateway(ScriptedGatewayType::UUID);
        GatewayService::forgotAvailable();
        [ScriptedGatewayType::$charges, ScriptedGatewayType::$answer, ScriptedGatewayType::$onCharge] = [[], 'paid', null];
    }

    private function subscription(): Subscription
    {
        $invoice = $this->createInvoice([], $this->createCustomerModel());
        $service = $this->createServiceModel($invoice->customer_id);
        $service->update(['invoice_id' => $invoice->id, 'expires_at' => now()->addDays(3)]);
        $subscription = Subscription::createOrUpdateForService($service, 'scripted_'.$service->customer_id);

        return $this->dueToday($subscription);
    }

    private function dueToday(Subscription $subscription): Subscription
    {
        $subscription->update(['billing_day' => now()->day]);

        return $subscription;
    }

    /** @return int[] the invoices charged */
    private function charged(): array
    {
        return array_column(ScriptedGatewayType::$charges, 1);
    }

    public function test_a_subscription_is_collected_on_its_billing_day_as_the_application_reads_it(): void
    {
        $this->travelTo('2027-02-02 00:30:00');
        [$due, $other] = [$this->subscription(), $this->subscription()];
        $other->update(['billing_day' => 1]);

        try {
            DB::statement("SET time_zone = '+00:00', timestamp = ".now()->timestamp);
            $this->assertSame('2027-02-01', DB::scalar('SELECT CURDATE()'));
            $this->artisan('services:notify-expiration')->assertSuccessful();
        } finally {
            DB::statement('SET time_zone = DEFAULT, timestamp = DEFAULT');
        }

        $this->assertSame([$due->service->invoice_id], $this->charged());
    }

    public function test_staff_remove_a_subscription_and_its_service_is_no_longer_renewed(): void
    {
        $subscription = $this->subscription();
        $invoice = $subscription->service->invoice;
        SubscriptionLog::insert(['subscription_id' => $subscription->id, 'invoice_id' => $invoice->id, 'paid_at' => now(), 'start_date' => now(), 'amount' => 12]);

        $this->performAdminAction('DELETE', route('admin.subscriptions.destroy', $subscription), [], ['admin.manage_invoices'])
            ->assertRedirect(route('admin.subscriptions.index'))
            ->assertSessionHas('success');
        $this->artisan('services:notify-expiration')->assertSuccessful();

        $this->assertSoftDeleted($subscription);
        $this->assertSame([], $this->charged());
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertSame([12.0], Subscription::withTrashed()->find($subscription->id)->logs->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
    }

    /** Whatever removed it: only the button of the staff also cancels it. */
    public function test_a_removed_subscription_still_marked_as_active_is_not_selected(): void
    {
        $subscription = $this->subscription();
        $this->assertSame([$subscription->service_id], Service::getSubscriptionCanBeRenew()->pluck('id')->all());

        $subscription->delete();

        $this->assertSame([], Service::getSubscriptionCanBeRenew()->pluck('id')->all());
    }

    public function test_a_subscription_removed_while_the_task_runs_is_not_charged_at_its_turn(): void
    {
        [$first, $second] = [$this->subscription(), $this->subscription()];
        ScriptedGatewayType::$onCharge = fn () => $second->delete();

        $this->artisan('services:notify-expiration')->assertSuccessful();

        $this->assertSame([$first->service->invoice_id], $this->charged());
    }

    public function test_the_last_refused_try_creates_no_other_subscription_when_its_own_is_gone(): void
    {
        Setting::updateSettings(['max_subscription_tries' => 1], null, false);
        $subscription = $this->subscription();
        ScriptedGatewayType::$answer = 'refused';
        ScriptedGatewayType::$onCharge = fn () => Subscription::find($subscription->id)->forceDelete();

        $this->artisan('services:notify-expiration')->assertFailed();

        $this->assertSame([$subscription->service->invoice_id], $this->charged());
        $this->assertSame(0, Subscription::withTrashed()->count());
    }

    #[TestWith(['cancelled'])]
    #[TestWith(['removed'])]
    public function test_a_customer_enables_the_renewal_again_and_is_charged_once(string $ended): void
    {
        $subscription = $this->subscription();
        $service = $subscription->service;
        $subscription->cancel();
        if ($ended === 'removed') {
            $subscription->delete();
        }

        $this->actingAs($service->customer)->post(route('front.services.subscription', $service), ['paymentmethod' => $subscription->payment_method_id])
            ->assertSessionHas('success');

        $again = Subscription::withTrashed()->sole();
        $this->assertSame([$subscription->id, 'active', null, null], [$again->id, $again->state, $again->cancelled_at, $again->deleted_at]);
        $this->dueToday($again);
        $this->artisan('services:notify-expiration')->assertSuccessful();
        $this->assertSame([$service->invoice_id], $this->charged());
    }

    public function test_a_subscription_enabled_again_has_all_its_tries(): void
    {
        Setting::updateSettings(['max_subscription_tries' => 2], null, false);
        $subscription = $this->subscription();
        $service = $subscription->service;
        ScriptedGatewayType::$answer = 'refused';
        $this->assertSame([['active', 1], ['cancelled', 2]], [$this->refusedTry($subscription), $this->refusedTry($subscription)]);

        $this->enable($subscription)->assertSessionHas('success');

        $this->get(route('front.services.show', ['service' => $service->uuid]))->assertOk()->assertSessionMissing('error');
        $this->assertSame([['active', 1], ['cancelled', 2]], [$this->refusedTry($subscription), $this->refusedTry($subscription)]);
        $this->assertCount(4, $this->charged());
    }

    public function test_a_subscription_in_use_keeps_its_count_of_tries_when_its_payment_method_is_chosen_again(): void
    {
        $subscription = $this->subscription();
        ScriptedGatewayType::$answer = 'refused';
        $this->assertSame(['active', 1], $this->refusedTry($subscription));

        $this->enable($subscription)->assertSessionHas('success');

        $this->assertSame(['active', 2], $this->refusedTry($subscription));
    }

    private function enable(Subscription $subscription): TestResponse
    {
        return $this->actingAs($subscription->customer)->post(route('front.services.subscription', $subscription->service), ['paymentmethod' => $subscription->payment_method_id]);
    }

    /** @return array{string, int} the state of the subscription and its refused tries */
    private function refusedTry(Subscription $subscription): array
    {
        $this->dueToday($subscription->fresh());
        $this->artisan('services:notify-expiration')->assertFailed();

        return [$subscription->fresh()->state, (int) Service::find($subscription->service_id)->getMetadata('renewal_tries')];
    }

    #[TestWith(['deleted'])]
    #[TestWith(['cancelled'])]
    public function test_the_end_of_a_service_ends_its_subscription(string $end): void
    {
        $subscription = $this->subscription();
        $service = $subscription->service;

        if ($end === 'deleted') {
            $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'delete', 'ids' => (string) $service->id])->assertSessionHas('error', '');
            $this->assertSoftDeleted($service);
        } else {
            rescue(fn () => $service->update(['status' => Service::STATUS_CANCELLED]), report: false);
            $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        }

        $this->assertSame('cancelled', $subscription->fresh()->state);
        $this->assertNotNull($subscription->fresh()->cancelled_at);
    }

    public function test_the_end_of_a_service_keeps_the_date_of_a_subscription_cancelled_before(): void
    {
        $subscription = $this->subscription();
        $subscription->forceFill(['state' => 'cancelled', 'cancelled_at' => '2026-01-02 03:04:05'])->save();

        $subscription->service->delete();

        $this->assertSame('2026-01-02 03:04:05', $subscription->fresh()->cancelled_at->toDateTimeString());
    }
}
