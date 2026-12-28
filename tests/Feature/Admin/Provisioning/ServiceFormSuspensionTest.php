<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\ServerlessProductType;
use Tests\TestCase;

class ServiceFormSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_REASON = 'Abuse report - outgoing spam';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:30:00');
    }

    public function test_a_service_suspended_from_the_form_carries_a_date_and_a_reason(): void
    {
        $service = $this->service(['status' => Service::STATUS_ACTIVE]);

        $this->saveForm($service, Service::STATUS_SUSPENDED);

        $this->assertSuspension($service, Service::SUSPEND_REASON_UNSPECIFIED, '2026-12-10 09:30:00');
        $this->assertFalse($service->fresh()->canRenew());
    }

    public function test_a_new_suspension_does_not_take_the_reason_of_a_past_one(): void
    {
        $pastSuspensions = [
            [Service::STATUS_ACTIVE, Service::SUSPEND_REASON_EXPIRED], [Service::STATUS_ACTIVE, self::STAFF_REASON],
            [Service::STATUS_CANCELLED, Service::SUSPEND_REASON_EXPIRED], [Service::STATUS_CANCELLED, null],
        ];
        foreach ($pastSuspensions as [$status, $reason]) {
            $service = $this->service(['status' => $status, 'suspended_at' => '2026-11-01 08:00:00', 'suspend_reason' => $reason]);

            $this->saveForm($service, Service::STATUS_SUSPENDED);

            $this->assertSuspension($service, Service::SUSPEND_REASON_UNSPECIFIED, '2026-12-10 09:30:00');
        }
    }

    public function test_a_service_set_back_to_active_from_the_form_leaves_its_suspension_behind(): void
    {
        $service = $this->service(['status' => Service::STATUS_SUSPENDED, 'suspended_at' => '2026-12-01 08:00:00', 'suspend_reason' => self::STAFF_REASON]);

        $this->saveForm($service, Service::STATUS_ACTIVE);

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertNull($service->fresh()->suspended_at);
        $this->assertNull($service->fresh()->suspend_reason);
    }

    public function test_the_form_keeps_the_suspension_of_a_service_whose_state_does_not_change(): void
    {
        $service = $this->service(['status' => Service::STATUS_SUSPENDED, 'suspended_at' => '2026-12-01 08:00:00', 'suspend_reason' => self::STAFF_REASON]);

        $this->saveForm($service, Service::STATUS_SUSPENDED);

        $this->assertSame('Edited service', $service->fresh()->name);
        $this->assertSuspension($service, self::STAFF_REASON, '2026-12-01 08:00:00');
    }

    public function test_a_cancelled_service_suspended_again_from_the_form_keeps_the_reason_given_by_staff(): void
    {
        $service = $this->service([
            'status' => Service::STATUS_CANCELLED, 'cancelled_at' => '2026-12-05 08:00:00',
            'suspended_at' => '2026-12-01 08:00:00', 'suspend_reason' => self::STAFF_REASON,
        ]);

        $this->saveForm($service, Service::STATUS_SUSPENDED);

        $this->assertSuspension($service, self::STAFF_REASON, '2026-12-01 08:00:00');
    }

    public function test_a_paid_renewal_lifts_a_suspension_stored_without_a_reason(): void
    {
        foreach ([null, ''] as $reason) {
            $service = $this->service(['status' => Service::STATUS_SUSPENDED, 'suspended_at' => '2026-12-01 08:00:00', 'suspend_reason' => $reason]);

            $service->fresh()->renew();

            $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
            $this->assertNull($service->fresh()->suspended_at);
        }
    }

    public function test_a_paid_renewal_keeps_a_suspension_chosen_in_the_form(): void
    {
        $service = $this->service(['status' => Service::STATUS_ACTIVE]);
        $this->saveForm($service, Service::STATUS_SUSPENDED);
        $expiresAt = $service->fresh()->expires_at;

        $service->fresh()->renew();

        $this->assertSuspension($service, Service::SUSPEND_REASON_UNSPECIFIED, '2026-12-10 09:30:00');
        $this->assertTrue($service->fresh()->expires_at->greaterThan($expiresAt));
    }

    public function test_a_service_without_a_server_keeps_the_reason_of_its_suspension(): void
    {
        app('extension')->addProductType(new ServerlessProductType);
        $service = $this->service(['status' => Service::STATUS_ACTIVE, 'type' => ServerlessProductType::UUID]);

        $service->suspend(self::STAFF_REASON, false);
        $service->fresh()->renew();

        $this->assertSuspension($service, self::STAFF_REASON, '2026-12-10 09:30:00');
    }

    private function service(array $attributes): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id);
        $service->update($attributes + ['billing' => 'monthly', 'expires_at' => '2026-12-20 00:00:00']);

        return $service->fresh();
    }

    private function saveForm(Service $service, string $status): void
    {
        $this->performAdminAction('PUT', route('admin.services.update', $service), [
            'name' => 'Edited service', 'customer_id' => $service->customer_id, 'type' => 'none', 'status' => $status,
            'currency' => 'USD', 'product_id' => 'none', 'server_id' => 'none', 'billing' => 'monthly', 'expires_at' => '2026-12-20',
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ])->assertSessionHasNoErrors();
    }

    private function assertSuspension(Service $service, string $reason, string $since): void
    {
        $stored = $service->fresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $stored->status);
        $this->assertSame($reason, $stored->suspend_reason);
        $this->assertSame($since, $stored->suspended_at?->format('Y-m-d H:i:s'));
    }
}
