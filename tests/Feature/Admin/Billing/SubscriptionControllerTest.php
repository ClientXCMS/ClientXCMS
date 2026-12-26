<?php

namespace Tests\Feature\Admin\Billing;

use App\Events\Resources\ResourceCreatedEvent;
use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionLog;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Billing\FakesSavedCardGateway;
use Tests\TestCase;

class SubscriptionControllerTest extends TestCase
{
    use FakesSavedCardGateway;
    use RefreshDatabase;

    private const PERMISSIONS = [Permission::MANAGE_INVOICES, Permission::MANAGE_SERVICES, Permission::SHOW_PAYMENT_METHODS];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSavedCardGateway();
    }

    private function service(array $attributes = []): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id);
        $service->forceFill(['billing' => 'monthly', ...$attributes])->saveQuietly();

        return $service->fresh();
    }

    private function subscribe(Service $service, string $paymentMethod, array $permissions = self::PERMISSIONS)
    {
        return $this->performAdminAction('POST', route('admin.subscriptions.store'), [
            'service_id' => $service->id,
            'paymentmethod' => $paymentMethod,
        ], $permissions);
    }

    public function test_the_creation_form_leads_to_an_active_subscription(): void
    {
        Event::fake([ResourceCreatedEvent::class]);
        $service = $this->service();
        $page = $this->performAdminAction('GET', route('admin.subscriptions.create', ['customer_id' => $service->customer_id]), [], self::PERMISSIONS);
        $page->assertOk()
            ->assertSee('action="'.route('admin.subscriptions.store').'"', false)
            ->assertSee('<option value="'.$service->id.'"', false)
            ->assertSee('<option value="card_'.$service->customer_id.'"', false)
            ->assertDontSee(str_replace($service->id, ':service', route('admin.services.subscription', ['service' => $service])), false);
        $this->assertStringStartsWith('<!doctype html>', strtolower(ltrim($page->getContent())));

        $this->subscribe($service, 'card_'.$service->customer_id)
            ->assertRedirect(route('admin.subscriptions.index'))
            ->assertSessionHas('success', __('admin.flash.created'));

        $subscription = Subscription::sole();
        $this->assertSame([$service->id, $service->customer_id, 'card_'.$service->customer_id, 'active'], [$subscription->service_id, $subscription->customer_id, $subscription->payment_method_id, $subscription->state]);
        Event::assertDispatchedTimes(ResourceCreatedEvent::class, 1);
        $this->performAdminAction('GET', route('admin.subscriptions.index'), [], self::PERMISSIONS)->assertOk()->assertSee($service->name);
    }

    public static function missingPermissions(): array
    {
        return array_combine(self::PERMISSIONS, array_map(fn (string $permission) => [$permission], self::PERMISSIONS));
    }

    #[DataProvider('missingPermissions')]
    public function test_creating_a_subscription_requires_each_permission(string $missing): void
    {
        $service = $this->service();
        $permissions = array_values(array_diff(self::PERMISSIONS, [$missing]));

        $this->performAdminAction('GET', route('admin.subscriptions.create', ['customer_id' => $service->customer_id]), [], $permissions)->assertForbidden();
        $this->subscribe($service, 'default', $permissions)->assertForbidden();
        $this->assertSame(0, Subscription::count());
    }

    public static function servicesNotOffered(): array
    {
        return [
            'suspended' => [['status' => Service::STATUS_SUSPENDED]],
            'one-time' => [['billing' => 'onetime']],
            'without expiration' => [['expires_at' => null]],
            'cancellation requested' => [['cancelled_at' => '2030-01-01 00:00:00']],
        ];
    }

    #[DataProvider('servicesNotOffered')]
    public function test_a_service_that_cannot_be_renewed_automatically_is_not_offered(array $attributes): void
    {
        $service = $this->service($attributes);

        $this->performAdminAction('GET', route('admin.subscriptions.create', ['customer_id' => $service->customer_id]), [], self::PERMISSIONS)
            ->assertOk()->assertDontSee('name="service_id"', false);
        $this->subscribe($service, 'default')->assertJsonValidationErrors(['service_id' => __('client.services.subscription.cannot')]);
        $this->assertSame(0, Subscription::count());
        $this->assertEquals($service->cancelled_at, $service->fresh()->cancelled_at);
    }

    public function test_a_service_with_an_active_subscription_is_not_offered(): void
    {
        $service = $this->service();
        Subscription::createOrUpdateForService($service, 'default');

        $this->performAdminAction('GET', route('admin.subscriptions.create', ['customer_id' => $service->customer_id]), [], self::PERMISSIONS)
            ->assertOk()->assertDontSee('name="service_id"', false);
        $this->subscribe($service, 'card_'.$service->customer_id)->assertJsonValidationErrors(['service_id']);
        $this->assertSame('default', Subscription::sole()->payment_method_id);
    }

    public function test_an_active_subscription_with_a_cancellation_date_can_be_created_again(): void
    {
        $service = $this->service();
        Subscription::createOrUpdateForService($service, 'default')->forceFill(['cancelled_at' => '2026-01-02 03:04:05'])->save();

        $this->performAdminAction('GET', route('admin.subscriptions.create', ['customer_id' => $service->customer_id]), [], self::PERMISSIONS)->assertSee('name="service_id"', false);
        $this->subscribe($service, 'default')->assertRedirect(route('admin.subscriptions.index'));

        $this->assertNull(Subscription::sole()->cancelled_at);
    }

    public function test_the_payment_method_belongs_to_the_customer_of_the_service(): void
    {
        $service = $this->service();
        $other = Customer::factory()->create();

        $this->subscribe($service, 'card_'.$other->id)->assertJsonValidationErrors(['paymentmethod']);
        $this->performAdminAction('POST', route('admin.subscriptions.store'), ['service_id' => $service->id], self::PERMISSIONS)->assertJsonValidationErrors(['paymentmethod']);
        $this->performAdminAction('POST', route('admin.subscriptions.store'), ['paymentmethod' => 'default'], self::PERMISSIONS)->assertJsonValidationErrors(['service_id']);
        $this->assertSame(0, Subscription::count());
    }

    public static function endedSubscriptions(): array
    {
        return ['cancelled' => [false], 'deleted' => [true]];
    }

    #[DataProvider('endedSubscriptions')]
    public function test_a_subscription_that_ended_is_renewed_again_once_created_again(bool $deleted): void
    {
        $service = $this->service();
        $invoice = Invoice::factory()->create(['customer_id' => $service->customer_id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'USD']);
        $service->forceFill(['invoice_id' => $invoice->id])->saveQuietly();
        $ended = Subscription::createOrUpdateForService($service, 'default');
        $ended->cancel();
        if ($deleted) {
            Subscription::whereKey($ended->id)->update(['deleted_at' => now()]);
        }

        $this->subscribe($service->fresh(), 'default')->assertRedirect(route('admin.subscriptions.index'));

        $subscription = Subscription::withTrashed()->sole();
        $this->assertSame(['active', null, null], [$subscription->state, $subscription->cancelled_at, $subscription->deleted_at]);
        Subscription::withTrashed()->update(['billing_day' => \DB::raw('DAY(CURDATE())')]);
        $this->assertSame([$service->id], Service::getSubscriptionCanBeRenew()->pluck('id')->all());
    }

    public function test_deleting_a_subscription_stops_the_renewal_and_keeps_its_payments(): void
    {
        $service = $this->service();
        $invoice = Invoice::factory()->create(['customer_id' => $service->customer_id, 'currency' => 'USD']);
        $subscription = Subscription::createOrUpdateForService($service, 'default');
        SubscriptionLog::insert(['subscription_id' => $subscription->id, 'invoice_id' => $invoice->id, 'paid_at' => now(), 'start_date' => now(), 'amount' => 10]);

        $this->performAdminAction('DELETE', route('admin.subscriptions.destroy', $subscription), [], [Permission::MANAGE_INVOICES])
            ->assertRedirect(route('admin.subscriptions.index'));

        $this->assertSoftDeleted($subscription);
        $this->assertFalse($service->fresh()->getSubscription()->isActive());
        $this->assertSame(1, SubscriptionLog::where('subscription_id', $subscription->id)->count());
    }

    public function test_deleting_a_cancelled_subscription_keeps_its_cancellation_date(): void
    {
        $subscription = Subscription::createOrUpdateForService($this->service(), 'default');
        $subscription->forceFill(['state' => 'cancelled', 'cancelled_at' => '2026-01-02 03:04:05'])->save();

        $this->performAdminAction('DELETE', route('admin.subscriptions.destroy', $subscription), [], [Permission::MANAGE_INVOICES])->assertRedirect();

        $this->assertSame('2026-01-02 03:04:05', Subscription::onlyTrashed()->sole()->cancelled_at->toDateTimeString());
    }

    public function test_a_subscription_opens_the_renewals_of_its_service(): void
    {
        $service = $this->service();
        $subscription = Subscription::createOrUpdateForService($service, 'default');
        $renewals = route('admin.services.show', ['service' => $service]).'#renewals';

        $this->performAdminAction('GET', route('admin.subscriptions.index', ['q' => $subscription->id]))->assertRedirect(route('admin.subscriptions.show', $subscription));
        $this->performAdminAction('GET', route('admin.subscriptions.show', $subscription))->assertRedirect($renewals);
        $this->performAdminAction('GET', route('admin.subscriptions.show', $subscription), [], [Permission::SHOW_SERVICES])->assertForbidden();
    }

    public function test_the_service_page_enables_the_renewal_without_a_billing_day(): void
    {
        $service = $this->service();

        $this->performAdminAction('POST', route('admin.services.subscription', ['service' => $service]), ['paymentmethod' => 'default'])
            ->assertRedirect(route('admin.services.show', ['service' => $service]))
            ->assertSessionHas('success', __('client.services.subscription.success', ['date' => Subscription::sole()->getNextPaymentDate()]));
    }

    public function test_deleting_a_service_ends_its_subscription(): void
    {
        $service = $this->service();
        Subscription::createOrUpdateForService($service, 'default');

        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'delete', 'ids' => (string) $service->id])->assertSessionMissing('error');

        $this->assertSoftDeleted($service);
        $this->assertSame('cancelled', Subscription::sole()->state);
    }

    public function test_cancelling_a_service_by_its_status_ends_its_subscription(): void
    {
        $service = $this->service();
        Subscription::createOrUpdateForService($service, 'default');

        $service->fresh()->update(['status' => Service::STATUS_CANCELLED]);

        $this->assertSame('cancelled', Subscription::sole()->state);
        $this->assertNotNull(Subscription::sole()->cancelled_at);
    }

    public function test_the_list_links_to_the_creation_for_the_roles_that_can_create(): void
    {
        $link = 'href="'.route('admin.subscriptions.create').'"';

        $this->performAdminAction('GET', route('admin.subscriptions.index'), [], self::PERMISSIONS)->assertOk()->assertSee($link, false);
        $this->performAdminAction('GET', route('admin.subscriptions.index'), [], [Permission::MANAGE_INVOICES])->assertOk()->assertDontSee($link, false);
    }
}
