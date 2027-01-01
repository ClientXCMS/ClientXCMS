<?php

namespace Tests\Feature\Services;

use App\Abstracts\AbstractServerType;
use App\Events\Core\Service\ServiceRenewed;
use App\Models\Account\Customer;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class RefusedServerRenewalTest extends TestCase
{
    use RefreshDatabase;

    private RecordingServerType $driver;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($this->driver));
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->service->type = RecordingServerType::UUID;
        $this->service->billing = 'monthly';
        $this->service->saveQuietly();
        $this->service = $this->service->fresh();
    }

    #[DataProvider('refusals')]
    public function test_a_renewal_refused_by_the_server_is_kept_and_shown_to_the_staff_only(string|\Throwable $refusal): void
    {
        $this->driver->renewRefusal = $refusal;

        $this->service->renew('quarterly');

        $kept = $this->service->fresh()->refusedServerRenewal();
        $this->assertSame(['quarterly'], $kept['billings']);
        $this->assertSame('Quota <b>reached</b>', $kept['message']);
        $this->assertNotNull($kept['failed_at']);
        $this->performAdminAction('GET', route('admin.services.show', $this->service), [], ['admin.show_services'])
            ->assertOk()->assertSee('Quota <b>reached</b>')->assertDontSee('Quota <b>reached</b>', false)
            ->assertDontSee(route('admin.services.retry_renewal', $this->service));
        $this->actingAs($this->service->customer, 'web')->get(route('front.services.show', ['service' => $this->service->uuid]))
            ->assertOk()->assertDontSee('Quota');
    }

    public static function refusals(): array
    {
        return ['answer' => ['Quota <b>reached</b>'], 'exception' => [new \RuntimeException('Quota <b>reached</b>')], 'error' => [new \TypeError('Quota <b>reached</b>')]];
    }

    public function test_a_retry_calls_the_server_once_more_for_the_same_paid_period(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew('quarterly');
        $stored = $this->service->fresh();
        $this->driver->renewRefusal = null;

        $this->retry()->assertSessionHas('success', __('provisioning.admin.services.renewals.refused.retried'));
        $this->retry()->assertSessionHas('error', __('provisioning.admin.services.renewals.refused.none'));

        $this->assertCount(2, $this->driver->renewed);
        $this->assertSame($this->driver->renewed[0], $this->driver->renewed[1], 'same billing cycle, same end date, same counter');
        $this->assertEquals($stored->expires_at, $this->service->fresh()->expires_at);
        $this->assertSame((int) $stored->renewals, (int) $this->service->fresh()->renewals);
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
        $this->assertNull($this->service->fresh()->delivery_errors);
    }

    public function test_a_retry_refused_again_keeps_one_renewal_with_the_latest_reason(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew();
        $this->driver->renewRefusal = 'Server down';

        $this->retry()->assertSessionHas('error', __('provisioning.admin.services.renewals.refused.failed', ['error' => 'Server down']));

        $kept = $this->service->fresh()->refusedServerRenewal();
        $this->assertSame(['monthly'], $kept['billings']);
        $this->assertSame('Server down', $kept['message']);
    }

    public function test_a_retry_from_an_outdated_copy_or_during_another_one_does_not_call_the_server(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew();
        $this->driver->renewRefusal = null;
        $outdated = $this->service->fresh();
        $outdated->getCachedMetadata();

        $lock = Cache::lock('service-server-renewal:'.$this->service->id, 60);
        $lock->get();
        $this->assertFalse($outdated->retryServerRenewal()->success);
        $lock->release();
        $this->assertCount(1, $this->driver->renewed);

        $this->assertTrue($this->service->fresh()->retryServerRenewal()->success);
        $this->assertNull($this->service->fresh()->getMetadata(Service::REGISTRAR_ORDER_KEY));
        $this->assertFalse($outdated->retryServerRenewal()->success);
        $this->assertCount(2, $this->driver->renewed);
    }

    public function test_the_next_paid_renewal_settles_the_refused_one_first(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew('quarterly');
        $this->driver->renewRefusal = null;

        $this->service->fresh()->renew('monthly');

        $this->assertSame([['quarterly', 1], ['quarterly', 1], ['monthly', 2]], array_map(fn (array $call) => [$call['billing'], $call['renewals']], $this->driver->renewed));
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
    }

    public function test_every_refused_period_stays_due(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew('quarterly');
        $this->service->fresh()->renew('monthly');
        $this->assertSame(['quarterly', 'monthly'], $this->service->fresh()->refusedServerRenewal()['billings']);
        $this->driver->renewRefusal = null;

        $this->assertTrue($this->service->fresh()->retryServerRenewal()->success);
        $this->assertSame(['monthly'], $this->service->fresh()->refusedServerRenewal()['billings']);
        $this->assertTrue($this->service->fresh()->retryServerRenewal()->success);
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
    }

    public function test_a_renewal_interrupted_before_the_server_is_called_can_be_retried(): void
    {
        Event::listen(ServiceRenewed::class, fn () => throw new \RuntimeException('Listener down'));

        $this->service->renew();

        $this->assertSame([], $this->driver->renewed);
        $this->assertSame(['monthly'], $this->service->fresh()->refusedServerRenewal()['billings']);
        $this->assertNull($this->service->renewingBilling, 'the next change of the end date is told to the server');
    }

    public function test_a_refusal_never_counts_as_a_failed_subscription_payment(): void
    {
        $this->service->renew();
        $this->driver->renewRefusal = 'Quota reached';
        Subscription::create(['customer_id' => $this->service->customer_id, 'service_id' => $this->service->id, 'state' => 'active', 'payment_method_id' => 'card', 'billing_day' => 5]);

        $this->service->fresh()->renew();
        $this->service->fresh()->retryServerRenewal();

        $service = $this->service->fresh();
        foreach (['renewal_error', 'renewal_tries', 'renewal_last_try'] as $key) {
            $this->assertNull($service->getMetadata($key));
        }
        $this->assertSame('active', $service->subscription->state);
    }

    public function test_the_server_is_told_once_of_a_paid_renewal_and_of_each_other_end_date_without_a_paid_period(): void
    {
        $this->service->renew('quarterly');
        $this->service->expires_at = $this->service->expires_at->copy()->addWeek();
        $this->service->save();

        $this->assertSame(['quarterly', null], array_column($this->driver->renewed, 'billing'));
    }

    public function test_a_server_type_with_nothing_to_renew_is_not_reported(): void
    {
        $type = new class extends AbstractServerType {};

        $this->assertTrue($type->onRenew($this->service)->success);
    }

    public function test_only_the_services_with_a_refused_renewal_are_counted(): void
    {
        $renewed = $this->createServiceModel($this->service->customer_id);
        $renewed->attachMetadata('note', 'kept');
        DB::table('metadata')->insert(['model_type' => Customer::class, 'model_id' => $renewed->id, 'key' => Service::REFUSED_RENEWAL_KEY, 'value' => '{}']);
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew('quarterly');

        $this->assertSame([$this->service->id], Service::withRefusedServerRenewal()->pluck('id')->all());
    }

    public function test_a_retry_needs_the_delivery_permission_and_a_service_in_use(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew();
        $this->driver->renewRefusal = null;

        $this->performAdminAction('POST', route('admin.services.retry_renewal', $this->service), [], ['admin.manage_services'])->assertForbidden();
        Service::whereKey($this->service->id)->update(['status' => Service::STATUS_EXPIRED]);
        $this->retry()->assertSessionHas('error', __('provisioning.admin.services.renewals.refused.none'));

        $this->assertCount(1, $this->driver->renewed);
    }

    public function test_the_staff_member_who_can_deliver_sees_the_retry_button(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew();

        $this->performAdminAction('GET', route('admin.services.show', $this->service))
            ->assertOk()->assertSee(route('admin.services.retry_renewal', $this->service));
    }

    private function retry(): \Illuminate\Testing\TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.retry_renewal', $this->service));
    }
}
