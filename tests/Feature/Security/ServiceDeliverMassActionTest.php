<?php

namespace Tests\Feature\Security;

use App\Events\Core\Service\ServiceDelivered;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The "deliver" services mass action provisions services like the delivery route:
 * it needs admin.deliver_services, not only admin.manage_services.
 */
class ServiceDeliverMassActionTest extends TestCase
{
    use RefreshDatabase;

    private function pendingService(): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_PENDING);
        $service->type = 'none';
        $service->save();

        return $service;
    }

    public function test_mass_deliver_requires_deliver_services(): void
    {
        $service = $this->pendingService();

        $this->performAdminAction('POST', route('admin.services.mass_action'),
            ['action' => 'deliver', 'ids' => (string) $service->id], ['admin.manage_services'])->assertStatus(403);

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
    }

    public function test_mass_deliver_works_with_deliver_services_and_other_actions_unchanged(): void
    {
        $service = $this->pendingService();

        $this->performAdminAction('POST', route('admin.services.mass_action'),
            ['action' => 'deliver', 'ids' => (string) $service->id], ['admin.manage_services', 'admin.deliver_services']);
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);

        $this->performAdminAction('POST', route('admin.services.mass_action'),
            ['action' => 'disable_suspension', 'ids' => (string) $service->id], ['admin.manage_services']);
        $this->assertTrue((bool) $service->fresh()->getMetadata('disable_suspension'));
    }

    public function test_mass_deliver_without_the_delivery_permission_leaves_the_service_untouched(): void
    {
        $service = $this->pendingService();

        $response = $this->performAdminAction('POST', route('admin.services.mass_action'),
            ['action' => 'deliver', 'ids' => (string) $service->id], ['admin.manage_services']);

        $service->refresh();
        $this->assertSame(Service::STATUS_PENDING, $service->status);
        $this->assertSame(0, (int) $service->delivery_attempts);
        $this->assertSame(403, $response->status());
    }

    public function test_mass_deliver_only_provisions_pending_services(): void
    {
        $active = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_ACTIVE);
        $active->type = 'none';
        $active->save();
        $attempts = (int) $active->fresh()->delivery_attempts;
        Event::fake([ServiceDelivered::class]);

        $this->performAdminAction('POST', route('admin.services.mass_action'),
            ['action' => 'deliver', 'ids' => (string) $active->id], ['admin.manage_services', 'admin.deliver_services']);

        $this->assertSame($attempts, (int) $active->fresh()->delivery_attempts);
        Event::assertNotDispatched(ServiceDelivered::class);
    }
}
