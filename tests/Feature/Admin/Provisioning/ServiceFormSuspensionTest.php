<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceFormSuspensionTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_REASON = 'Abuse report - outgoing spam';

    private const REASON_NOT_GIVEN = 'No reason provided';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:30:00');
    }

    public function test_a_service_suspended_from_the_form_carries_a_date_and_a_reason(): void
    {
        $service = $this->service(['status' => Service::STATUS_ACTIVE]);

        $this->saveForm($service, Service::STATUS_SUSPENDED);

        $this->assertSuspension($service, self::REASON_NOT_GIVEN, '2026-12-10 09:30:00');
        $this->assertFalse($service->fresh()->canRenew());
    }

    public function test_a_new_suspension_does_not_take_the_reason_of_a_past_one(): void
    {
        $pastSuspensions = [
            [Service::STATUS_ACTIVE, Service::SUSPEND_REASON_EXPIRED, '2026-11-01 08:00:00'], [Service::STATUS_ACTIVE, self::STAFF_REASON, '2026-11-01 08:00:00'],
            [Service::STATUS_CANCELLED, Service::SUSPEND_REASON_EXPIRED, '2026-11-01 08:00:00'], [Service::STATUS_CANCELLED, null, '2026-11-01 08:00:00'],
            // Lifted by staff, then cancelled: the date is gone, the reason stayed.
            [Service::STATUS_CANCELLED, self::STAFF_REASON, null],
        ];
        foreach ($pastSuspensions as [$status, $reason, $since]) {
            $service = $this->service(['status' => $status, 'suspended_at' => $since, 'suspend_reason' => $reason]);

            $this->saveForm($service, Service::STATUS_SUSPENDED);

            $this->assertSuspension($service, self::REASON_NOT_GIVEN, '2026-12-10 09:30:00');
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

        $this->assertSuspension($service, self::REASON_NOT_GIVEN, '2026-12-10 09:30:00');
        $this->assertTrue($service->fresh()->expires_at->greaterThan($expiresAt));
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
