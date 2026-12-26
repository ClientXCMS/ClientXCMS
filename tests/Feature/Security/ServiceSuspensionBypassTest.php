<?php

namespace Tests\Feature\Security;

use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\CancellationReasonSeeder;
use Database\Seeders\GatewaySeeder;
use Database\Seeders\ServerSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A suspension decided by staff must stay in place until staff lifts it:
 * the customer cannot undo it through the cancel endpoint, an upgrade or a renewal payment.
 */
class ServiceSuspensionBypassTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_REASON = 'Abuse report - outgoing spam';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ServerSeeder::class);
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        $this->seed(CancellationReasonSeeder::class);
        // Services are priced in USD here, and the balance only settles invoices in the store currency.
        Setting::updateSettings(['store_currency' => 'USD']);
    }

    private function suspendedByStaff($customer, array $attributes = []): Service
    {
        /** @var Service $service */
        $service = $this->createServiceModel($customer->id);
        $service->update(array_merge([
            'billing' => 'monthly',
            'status' => Service::STATUS_SUSPENDED,
            'suspended_at' => now()->subDay(),
            'suspend_reason' => self::STAFF_REASON,
        ], $attributes));

        return $service->fresh();
    }

    private function payWithBalance($customer, Invoice $invoice): void
    {
        $customer->update(['balance' => 1000]);
        $this->actingAs($customer->fresh())->followingRedirects()
            ->get(route('front.invoices.pay', ['invoice' => $invoice->uuid, 'gateway' => 'balance']));
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
    }

    public function test_cancel_then_uncancel_does_not_reactivate_a_suspended_service(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer);

        $this->actingAs($customer)->post(route('front.services.cancel', ['service' => $service->uuid]), [
            'reason' => (string) CancellationReason::first()->id,
            'expiration' => 'now',
        ])->assertRedirect();
        $this->assertNotNull($service->fresh()->cancelled_at);

        $this->actingAs($customer)->post(route('front.services.cancel', ['service' => $service->uuid]))
            ->assertRedirect(route('front.services.show', ['service' => $service->uuid]))
            ->assertSessionHas('error');

        $service->refresh();
        $this->assertNotSame(Service::STATUS_ACTIVE, $service->status);
        $this->assertNotNull($service->cancelled_at);
        $this->assertFalse($service->isActivated());
    }

    public function test_sub_user_cannot_reactivate_a_suspended_service_either(): void
    {
        $owner = $this->createCustomerModel();
        $sub = $this->createCustomerModel();
        $service = $this->suspendedByStaff($owner);
        $this->createSubUser($owner, ['service.show', 'service.cancel'], sub: $sub);

        $this->actingAs($sub)->post(route('front.services.cancel', ['service' => $service->uuid]), [
            'reason' => (string) CancellationReason::first()->id,
            'expiration' => 'now',
        ])->assertRedirect();
        $this->actingAs($sub)->post(route('front.services.cancel', ['service' => $service->uuid]))->assertRedirect();

        $this->assertNotSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_undoing_an_end_of_period_cancellation_keeps_the_suspension(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer, [
            'cancelled_at' => now()->addDays(10),
            'cancelled_reason' => 'No longer needed',
        ]);
        $this->assertTrue($service->canUncancel());

        $this->actingAs($customer)->post(route('front.services.cancel', ['service' => $service->uuid]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $service->refresh();
        $this->assertNull($service->cancelled_at);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
    }

    public function test_customer_can_still_undo_an_end_of_period_cancellation_of_an_active_service(): void
    {
        $customer = $this->createCustomerModel();
        /** @var Service $service */
        $service = $this->createServiceModel($customer->id);
        $service->update(['billing' => 'monthly', 'cancelled_at' => now()->addDays(10), 'cancelled_reason' => 'No longer needed']);

        $this->actingAs($customer)->post(route('front.services.cancel', ['service' => $service->uuid]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $service->refresh();
        $this->assertNull($service->cancelled_at);
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
    }

    public function test_upgrade_is_refused_on_a_suspended_service(): void
    {
        $product = $this->createProductModel();
        $bigger = $this->createProductModel('active', 1, ['monthly' => 20]);
        $bigger->sort_order = 10;
        $bigger->save();
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer, ['product_id' => $product->id, 'expires_at' => now()->addDay()]);

        $this->actingAs($customer)
            ->get(route('front.services.upgrade_process', ['service' => $service->uuid, 'product' => $bigger->id]))
            ->assertNotFound();

        $this->assertSame(0, Upgrade::where('service_id', $service->id)->count());
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
    }

    public function test_paying_an_older_renewal_invoice_does_not_lift_a_staff_suspension(): void
    {
        $customer = $this->createCustomerModel();
        /** @var Service $service */
        $service = $this->createServiceModel($customer->id);
        $service->update(['billing' => 'monthly']);
        $expiresAt = $service->fresh()->expires_at;

        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']));
        $invoice = InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->firstOrFail()->invoice;
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->status);

        $service->refresh();
        $this->assertTrue($service->suspend(self::STAFF_REASON, false)->success);
        $this->assertSame(self::STAFF_REASON, $service->fresh()->suspend_reason);

        $this->payWithBalance($customer, $invoice);

        $service->refresh();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertNotNull($service->suspended_at);
        // The paid period is still credited to the service.
        $this->assertTrue($service->expires_at->greaterThan($expiresAt));
    }

    public function test_paying_an_older_renewal_invoice_does_not_lift_a_staff_suspension_given_without_a_reason(): void
    {
        $customer = $this->createCustomerModel();
        /** @var Service $service */
        $service = $this->createServiceModel($customer->id);
        $service->update(['billing' => 'monthly']);

        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']));
        $invoice = InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->firstOrFail()->invoice;

        [$result] = ServiceService::changeServiceStatus(Request::create('/', 'POST'), $service->fresh(), 'suspend');
        $this->assertTrue($result->success);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);

        $this->payWithBalance($customer, $invoice);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
    }

    public function test_paying_a_renewal_still_lifts_a_suspension_for_expiry(): void
    {
        $customer = $this->createCustomerModel();
        /** @var Service $service */
        $service = $this->createServiceModel($customer->id);
        $service->update(['billing' => 'monthly', 'expires_at' => now()->subDay()]);

        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']));
        $invoice = InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->firstOrFail()->invoice;

        // Same call as the services:expire command, on a French install (translated reason is stored).
        app()->setLocale('fr');
        $service->refresh();
        $this->assertTrue($service->suspend(__('client.alerts.suspended_reason_expired'), false)->success);
        app()->setLocale('en');
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);

        $this->payWithBalance($customer, $invoice);

        $service->refresh();
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
        $this->assertNull($service->suspended_at);
    }

    public function test_undoing_an_end_of_period_cancellation_keeps_an_active_service_with_a_stale_suspension_date_active(): void
    {
        $customer = $this->createCustomerModel();
        /** @var Service $service */
        $service = $this->createServiceModel($customer->id);
        // Unsuspended by an admin edit (or migrated from v1): suspended_at was left behind.
        $service->update(['billing' => 'monthly', 'status' => Service::STATUS_ACTIVE, 'suspended_at' => now()->subMonth()]);
        $service->refresh();
        $this->assertTrue($service->cancel('No longer needed', now()->addDays(10)->toDateTime(), false)->success);
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);

        $this->actingAs($customer)->post(route('front.services.cancel', ['service' => $service->uuid]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $service->refresh();
        $this->assertNull($service->cancelled_at);
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
    }

    public function test_a_service_suspended_by_the_expire_command_can_be_renewed_whatever_the_locale(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $customer = $this->createCustomerModel();
        /** @var Service $service */
        $service = $this->createServiceModel($customer->id);
        $service->update(['billing' => 'monthly', 'expires_at' => now()->subDay()]);

        app()->setLocale('fr');
        $this->artisan('services:expire');
        app()->setLocale('en');

        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertTrue($service->isSuspendedForExpiry());
        $this->assertTrue($service->canRenew());
        $this->assertSame(__(Service::SUSPEND_REASON_EXPIRED, [], 'fr'), $service->suspendReasonLabel('fr'));

        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']));
        $invoice = InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->firstOrFail()->invoice;
        $this->payWithBalance($customer, $invoice);

        $service->refresh();
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
        $this->assertNull($service->suspended_at);
    }

    public function test_a_staff_suspension_cannot_be_renewed_from_the_services_page(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer);

        $this->assertFalse($service->isSuspendedForExpiry());
        $this->assertFalse($service->canRenew());
        $this->assertSame(self::STAFF_REASON, $service->suspendReasonLabel());
    }

    public function test_the_renew_action_keeps_a_staff_suspension_in_every_locale_and_still_renews_an_expired_service(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $customer = $this->createCustomerModel();
        $staff = $this->suspendedByStaff($customer, ['expires_at' => now()->addDays(3)]);
        $expired = $this->suspendedByStaff($customer, [
            'expires_at' => now()->subDay(),
            'suspend_reason' => trans(Service::SUSPEND_REASON_EXPIRED, [], 'fr'),
        ]);
        $this->assertNotSame(Service::SUSPEND_REASON_EXPIRED, $expired->suspend_reason);

        foreach (['en', 'fr', 'es'] as $locale) {
            app()->setLocale($locale);
            $this->actingAs($customer)
                ->get(route('front.services.renew', ['service' => $staff->uuid, 'gateway' => 'balance']))
                ->assertRedirect(route('front.services.show', ['service' => $staff->uuid]))
                ->assertSessionHas('error');
            $this->actingAs($customer)
                ->post(route('front.services.billing', ['service' => $staff->uuid]), ['billing' => 'monthly', 'gateway' => 'balance', 'pay' => 1])
                ->assertRedirect(route('front.services.show', ['service' => $staff->uuid]));
        }
        app()->setLocale('en');

        $this->assertSame(0, InvoiceItem::where('type', 'renewal')->where('related_id', $staff->id)->count());
        $this->assertSame(Service::STATUS_SUSPENDED, $staff->fresh()->status);
        $this->assertSame(self::STAFF_REASON, $staff->fresh()->suspend_reason);

        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $expired->uuid, 'gateway' => 'balance']));
        $this->assertSame(1, InvoiceItem::where('type', 'renewal')->where('related_id', $expired->id)->count());
    }

    public static function reasonsDecidedByStaff(): array
    {
        return [
            'reason given by staff' => [self::STAFF_REASON],
            'no reason given by staff' => [Service::SUSPEND_REASON_UNSPECIFIED],
            'customer blocked by staff' => [Service::SUSPEND_REASON_CUSTOMER_BANNED],
            'no reason stored by an older version' => [null],
        ];
    }

    public static function reasonsStoredForExpiry(): array
    {
        return [
            'translation key' => [null],
            'reason translated by an older version' => ['fr'],
        ];
    }

    private function cancelFromTheServicesPage($customer, Service $service, string $expiration): void
    {
        $this->actingAs($customer)->post(route('front.services.cancel', ['service' => $service->uuid]), [
            'reason' => (string) CancellationReason::first()->id,
            'expiration' => $expiration,
        ])->assertRedirect()->assertSessionHas('success');
    }

    #[DataProvider('reasonsDecidedByStaff')]
    public function test_a_staff_suspension_keeps_its_reason_once_an_end_of_period_cancellation_takes_effect(?string $reason): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer, ['expires_at' => now()->addDays(3), 'suspend_reason' => $reason]);
        // The services page of a customer only cancels at once: an end of period cancellation is set by staff.
        [$result] = ServiceService::changeServiceStatus(Request::create('/', 'POST', [
            'reason' => CancellationReason::first()->id,
            'expiration' => 'end_of_period',
        ]), $service, 'cancel');
        $this->assertTrue($result->success);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);

        $this->travelTo(now()->addDays(4));
        $this->artisan('services:expire');
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->artisan('services:expire');

        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertSame($reason, $service->suspend_reason);
        $this->assertFalse($service->canRenew());
        Notification::assertNotSentTo($customer, ServiceSuspendedEmail::class);
    }

    public function test_a_staff_suspension_cannot_be_renewed_after_an_immediate_cancellation(): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer, ['expires_at' => now()->addDays(3)]);
        $this->cancelFromTheServicesPage($customer, $service, 'now');

        $this->artisan('services:expire');
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->travelTo(now()->addDays(4));
        $this->artisan('services:expire');

        $service->refresh();
        $this->assertFalse($service->canRenew());
        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']))
            ->assertRedirect(route('front.services.show', ['service' => $service->uuid]))
            ->assertSessionHas('error', __('client.alerts.cannot_renew'));
        $this->assertSame(0, InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->count());
        $this->assertSame(self::STAFF_REASON, $service->fresh()->suspend_reason);
    }

    public function test_a_paid_renewal_does_not_lift_a_staff_suspension_after_a_cancellation(): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer, ['expires_at' => now()->addDays(3)]);
        $this->cancelFromTheServicesPage($customer, $service, 'now');

        $this->artisan('services:expire');
        $this->travelTo(now()->addDays(4));
        $this->artisan('services:expire');

        // Same call as the delivery of a paid renewal line.
        $service->refresh();
        $service->renew();

        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertNotNull($service->suspended_at);
        $this->assertSame(self::STAFF_REASON, $service->suspend_reason);
        $this->assertTrue($service->expires_at->isFuture());
    }

    #[DataProvider('reasonsStoredForExpiry')]
    public function test_a_service_suspended_for_expiry_then_cancelled_stays_suspended_for_expiry(?string $storedIn): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $reason = $storedIn === null ? Service::SUSPEND_REASON_EXPIRED : trans(Service::SUSPEND_REASON_EXPIRED, [], $storedIn);
        $service = $this->suspendedByStaff($customer, ['expires_at' => now()->subDay(), 'suspend_reason' => $reason]);
        $this->assertTrue($service->isSuspendedForExpiry());
        $this->cancelFromTheServicesPage($customer, $service, 'now');

        $this->artisan('services:expire');
        $this->artisan('services:expire');

        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertSame(Service::SUSPEND_REASON_EXPIRED, $service->suspend_reason);
        // Already announced when the service was suspended.
        Notification::assertNotSentTo($customer, ServiceSuspendedEmail::class);
    }

    public function test_a_service_restored_by_staff_then_cancelled_is_suspended_for_expiry(): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer, ['expires_at' => now()->addDays(3)]);
        $this->assertTrue($service->unsuspend()->success);
        $this->assertNull($service->fresh()->suspend_reason);
        $this->cancelFromTheServicesPage($customer, $service->fresh(), 'now');

        $this->artisan('services:expire');
        $this->travelTo(now()->addDays(4));
        $this->artisan('services:expire');

        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertSame(Service::SUSPEND_REASON_EXPIRED, $service->suspend_reason);
        Notification::assertSentTo($customer, ServiceSuspendedEmail::class);
    }

    public function test_an_active_service_with_a_stale_suspension_is_suspended_for_expiry_and_renewed_by_its_customer(): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        // Set back to active from the edit form: the suspension date and its reason were left behind.
        $service = $this->suspendedByStaff($customer, ['status' => Service::STATUS_ACTIVE, 'expires_at' => now()->subDay()]);

        $this->artisan('services:expire');

        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertSame(Service::SUSPEND_REASON_EXPIRED, $service->suspend_reason);
        $this->assertTrue($service->canRenew());
        Notification::assertSentTo($customer, ServiceSuspendedEmail::class);

        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']));
        $invoice = InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->firstOrFail()->invoice;
        $this->payWithBalance($customer, $invoice);

        $service->refresh();
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
        $this->assertNull($service->suspended_at);
    }

    public function test_a_service_suspended_again_by_staff_after_an_expiry_stays_suspended_once_paid(): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $service->update(['billing' => 'monthly', 'expires_at' => now()->subDay()]);
        $this->assertTrue($service->fresh()->suspendForExpiry()->success);
        $this->assertSame(Service::SUSPEND_REASON_EXPIRED, $service->fresh()->suspend_reason);

        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'unsuspend']))->assertSessionHas('success');
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->actingAs($customer, 'web')->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']));
        $invoice = InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->firstOrFail()->invoice;

        // Staff send the form as the page shows it.
        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'suspend']), ['reason' => $this->shownReason($service)])->assertSessionHas('success');
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        // The admin requests above changed the default guard.
        Auth::shouldUse('web');
        $this->payWithBalance($customer, $invoice);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
    }

    public function test_the_suspension_form_does_not_start_from_the_reason_of_a_past_suspension(): void
    {
        $customer = $this->createCustomerModel();
        $active = $this->createServiceModel($customer->id);
        $active->update(['suspend_reason' => self::STAFF_REASON]);

        $this->assertSame('', $this->shownReason($active));
        $this->assertSame(self::STAFF_REASON, $this->shownReason($this->suspendedByStaff($customer)));
    }

    private function shownReason(Service $service): string
    {
        $html = $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk()->getContent();
        $action = $service->fresh()->isActivated() ? 'suspend' : 'unsuspend';
        $form = explode('</form>', explode('action="'.route('admin.services.action', ['service' => $service, 'action' => $action]).'"', $html)[1])[0];
        $this->assertSame(1, preg_match('/<textarea[^>]*name="reason"[^>]*>(.*?)<\/textarea>/s', $form, $match));

        return html_entity_decode(trim($match[1]), ENT_QUOTES);
    }
}
