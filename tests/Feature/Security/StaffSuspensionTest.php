<?php

namespace Tests\Feature\Security;

use App\Contracts\Provisioning\ServerTypeInterface;
use App\Core\NoneProductType;
use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Service;
use Database\Seeders\CancellationReasonSeeder;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\GatewaySeeder;
use Database\Seeders\ServerSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A suspension decided by staff stays in place until staff lifts it.
 */
class StaffSuspensionTest extends TestCase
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
        CustomerAccountAccess::create([
            'owner_customer_id' => $owner->id,
            'sub_customer_id' => $sub->id,
            'permissions' => ['service.show', 'service.cancel'],
            'all_services' => true,
        ]);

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

        $this->actingAs($customer)->get(route('front.services.upgrade', ['service' => $service->uuid]))->assertNotFound();
        $this->actingAs($customer)
            ->get(route('front.services.upgrade_process', ['service' => $service->uuid, 'product' => $bigger->id]))
            ->assertNotFound();

        $this->assertSame(0, Upgrade::where('service_id', $service->id)->count());
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
    }

    public function test_the_upgrade_page_is_served_for_an_active_service(): void
    {
        $product = $this->createProductModel();
        $bigger = $this->createProductModel('active', 1, ['monthly' => 20]);
        $bigger->update(['sort_order' => 10]);
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer, ['product_id' => $product->id, 'status' => Service::STATUS_ACTIVE, 'suspended_at' => null]);

        $this->actingAs($customer)->get(route('front.services.upgrade', ['service' => $service->uuid]))->assertOk();
    }

    public function test_a_service_without_a_server_stores_the_reason_of_its_suspension(): void
    {
        app('extension')->addProductType(new class extends NoneProductType
        {
            protected string $uuid = 'without_server';

            public function server(): ?ServerTypeInterface
            {
                return null;
            }
        });
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['type' => 'without_server']);

        $this->assertTrue($service->fresh()->suspend(self::STAFF_REASON, false)->success);

        $this->assertSame([Service::STATUS_SUSPENDED, self::STAFF_REASON], [$service->fresh()->status, $service->fresh()->suspend_reason]);
    }

    public function test_staff_undoing_an_immediate_cancellation_find_the_suspension_in_place(): void
    {
        $service = $this->suspendedByStaff($this->createCustomerModel());
        $this->assertTrue($service->cancel('No longer needed', now()->toDateTime(), true)->success);

        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'cancel']))->assertSessionHas('success');

        $this->assertNull($service->fresh()->cancelled_at);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
    }

    public function test_the_mass_action_stores_a_reason_when_staff_give_none(): void
    {
        Notification::fake();
        $service = $this->createServiceModel($this->createCustomerModel()->id);

        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'suspend', 'ids' => (string) $service->id])->assertSessionHas('success');

        $this->assertSame([Service::STATUS_SUSPENDED, 'No reason provided'], [$service->fresh()->status, $service->fresh()->suspend_reason]);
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
        Notification::fake();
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
        $this->assertSame('Le service a expiré', $service->suspendReasonLabel('fr'));

        $this->actingAs($customer)
            ->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']));
        $invoice = InvoiceItem::where('type', 'renewal')->where('related_id', $service->id)->firstOrFail()->invoice;
        $this->payWithBalance($customer, $invoice);

        $service->refresh();
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
        $this->assertNull($service->suspended_at);
    }

    public function test_the_expiry_reason_is_written_in_the_language_of_the_reader(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        $customer = $this->createCustomerModel();
        $customer->update(['locale' => 'fr_FR']);
        $service = $this->suspendedByStaff($customer, ['suspend_reason' => Service::SUSPEND_REASON_EXPIRED]);
        $label = trans(Service::SUSPEND_REASON_EXPIRED, [], 'fr');
        app('translator')->addLines([Service::SUSPEND_REASON_EXPIRED => 'The service has expired'], 'en');
        app()->setLocale('en');

        $mail = (string) (new ServiceSuspendedEmail($service, Service::SUSPEND_REASON_EXPIRED))->toMail($customer->fresh())->render();
        $this->assertStringContainsString($label, $mail);
        $this->assertStringNotContainsString(Service::SUSPEND_REASON_EXPIRED, $mail);

        app()->setLocale('fr');
        $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk()->assertDontSee(Service::SUSPEND_REASON_EXPIRED);
        $key = $customer->createToken('client-api', ['client-api'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($key)->getJson(route('api.client.services.show', $service))->assertOk()
            ->assertJsonFragment(['reason' => $label]);
    }

    public function test_a_staff_suspension_cannot_be_renewed_from_the_services_page(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->suspendedByStaff($customer);

        $this->assertFalse($service->isSuspendedForExpiry());
        $this->assertFalse($service->canRenew());
        $this->assertSame(self::STAFF_REASON, $service->suspendReasonLabel());
    }
}
