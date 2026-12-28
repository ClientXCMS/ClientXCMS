<?php

namespace Tests\Feature\Services;

use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class RefusedEndDateTest extends TestCase
{
    use RefreshDatabase;

    private RecordingServerType $driver;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-01 10:00:00');
        $this->driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($this->driver));
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->service->forceFill(['type' => RecordingServerType::UUID, 'billing' => 'monthly', 'status' => Service::STATUS_ACTIVE, 'expires_at' => '2026-03-20 10:00:00'])->saveQuietly();
        $this->service = $this->service->fresh();
    }

    #[DataProvider('changes')]
    public function test_an_end_date_refused_by_the_server_is_kept_and_shown_to_the_staff_only(\Closure $change, string $expected): void
    {
        foreach (['answer' => 'Quota <b>reached</b>', 'error' => new \TypeError('Quota <b>reached</b>')] as $case => $refusal) {
            Service::whereKey($this->service->id)->update(['expires_at' => '2026-03-20 10:00:00']);
            $this->driver->renewed = [];
            $this->driver->renewRefusal = $refusal;

            $change($this->service->fresh());

            $service = $this->service->fresh();
            $this->assertSame($expected, $service->expires_at->toDateString(), $case);
            $this->assertSame([['billing' => null, 'expires_at' => $expected, 'renewals' => (int) $service->renewals]], $this->driver->renewed, $case);
            $this->assertSame([[], true, 'Quota <b>reached</b>'], array_values(array_intersect_key($service->refusedServerRenewal(), array_flip(['billings', 'end_date', 'message']))), $case);
            $this->assertSame('Quota <b>reached</b>', $service->delivery_errors, $case);
            $this->assertTrue(Service::withServerError()->whereKey($service->id)->exists(), $case);
        }

        $this->performAdminAction('GET', route('admin.services.show', $this->service))->assertOk()
            ->assertSee(__('provisioning.admin.services.renewals.refused.end_date_title'))
            ->assertSee('Quota <b>reached</b>')->assertDontSee('Quota <b>reached</b>', false)
            ->assertSee(route('admin.services.retry_renewal', $this->service));
        $this->actingAs($this->service->customer, 'web')->get(route('front.services.show', ['service' => $this->service->uuid]))
            ->assertOk()->assertDontSee('Quota');
    }

    public static function changes(): array
    {
        return [
            'date typed by the staff' => [fn (Service $service) => $service->update(['expires_at' => '2026-05-01 10:00:00']), '2026-05-01'],
            'days added' => [fn (Service $service) => $service->addDays(5), '2026-03-25'],
            'days removed' => [fn (Service $service) => $service->subDays(5), '2026-03-15'],
        ];
    }

    #[DataProvider('massActions')]
    public function test_the_mass_action_tells_the_reason_of_the_server(string $action, string $expected): void
    {
        $this->driver->renewRefusal = 'Quota reached';

        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => $action, 'ids' => (string) $this->service->id, 'input' => '5'])
            ->assertSessionMissing('success');

        $this->assertStringContainsString(__('provisioning.admin.services.renewals.refused.end_date_saved', ['error' => 'Quota reached']), session('error'));
        $this->assertSame($expected, $this->service->fresh()->expires_at->toDateString());
    }

    public static function massActions(): array
    {
        return ['add' => ['add_days', '2026-03-25'], 'remove' => ['sub_days', '2026-03-15']];
    }

    public function test_an_accepted_end_date_leaves_nothing_to_settle(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->addDays(5);
        $this->driver->renewRefusal = null;

        $this->assertTrue($this->service->fresh()->addDays(5)->success);

        $this->assertNull($this->service->fresh()->refusedServerRenewal());
        $this->assertNull($this->service->fresh()->delivery_errors);
    }

    public function test_a_retry_sends_the_end_date_without_a_paid_period(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->addDays(5);
        $this->driver->renewRefusal = 'Server down';
        $this->assertFalse($this->service->fresh()->retryServerRenewal()->success);
        $this->assertSame('Server down', $this->service->fresh()->refusedServerRenewal()['message']);
        $this->driver->renewRefusal = null;

        $this->performAdminAction('POST', route('admin.services.retry_renewal', $this->service))
            ->assertSessionHas('success', __('provisioning.admin.services.renewals.refused.retried'));

        $this->assertSame([null, null, null], array_column($this->driver->renewed, 'billing'));
        $this->assertSame(['2026-03-25'], array_values(array_unique(array_column($this->driver->renewed, 'expires_at'))));
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
    }

    public function test_a_paid_renewal_stays_due_when_the_end_date_changes(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->renew('quarterly');
        $this->service->fresh()->addDays(5);
        $kept = $this->service->fresh()->refusedServerRenewal();
        $this->assertSame([['quarterly'], true], [$kept['billings'], $kept['end_date']]);
        $this->driver->renewRefusal = null;

        $this->service->fresh()->addDays(5);
        $kept = $this->service->fresh()->refusedServerRenewal();
        $this->assertSame([['quarterly'], false], [$kept['billings'], $kept['end_date']]);
        $this->assertSame('Quota reached', $this->service->fresh()->delivery_errors);

        $this->assertTrue($this->service->fresh()->retryServerRenewal()->success);
        $this->assertSame('quarterly', array_pop($this->driver->renewed)['billing']);
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
    }

    public function test_the_next_paid_renewal_carries_the_refused_end_date(): void
    {
        $this->driver->renewRefusal = 'Quota reached';
        $this->service->addDays(5);
        $this->driver->renewed = [];
        $this->driver->renewRefusal = null;

        $this->service->fresh()->renew('monthly');

        $this->assertSame([['billing' => 'monthly', 'expires_at' => '2026-04-25', 'renewals' => (int) $this->service->fresh()->renewals]], $this->driver->renewed);
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
    }

    public function test_a_service_that_is_not_in_use_has_no_end_date_to_settle(): void
    {
        $this->driver->renewRefusal = 'Unknown account';

        $this->service->expire();
        $this->assertSame(Service::STATUS_EXPIRED, $this->service->fresh()->status);
        $this->assertNull($this->service->fresh()->refusedServerRenewal());

        $this->service->forceFill(['status' => Service::STATUS_PENDING])->saveQuietly();
        $this->service->fresh()->update(['expires_at' => '2026-05-01 10:00:00']);
        $this->assertNull($this->service->fresh()->refusedServerRenewal());
        $this->assertFalse(Service::withServerError()->whereKey($this->service->id)->exists());
    }

    public function test_a_first_end_date_leaves_the_date_of_an_option_as_it_was(): void
    {
        Service::whereKey($this->service->id)->update(['expires_at' => null]);
        $option = $this->createOptionModel();
        $dated = $this->service->configoptions()->create(['config_option_id' => $option->id, 'key' => $option->key, 'value' => '10', 'expires_at' => '2026-03-20 10:00:00', 'quantity' => 1]);

        $this->service->fresh()->update(['expires_at' => '2026-05-01 10:00:00']);

        $this->assertSame('2026-05-01', $this->service->fresh()->expires_at->toDateString());
        $this->assertSame('2026-03-20', $dated->fresh()->expires_at->toDateString());
    }

    public function test_the_options_follow_the_end_date_that_the_server_refused(): void
    {
        $option = $this->createOptionModel();
        $followed = $this->service->configoptions()->create(['config_option_id' => $option->id, 'key' => $option->key, 'value' => '10', 'expires_at' => '2026-03-20 10:00:00', 'quantity' => 1]);
        $this->driver->renewRefusal = 'Quota reached';

        $this->service->fresh()->addDays(5);

        $this->assertSame('2026-03-25', $followed->fresh()->expires_at->toDateString());
    }
}
