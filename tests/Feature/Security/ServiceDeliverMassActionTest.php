<?php

namespace Tests\Feature\Security;

use App\Events\Core\Service\ServiceDelivered;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ServiceDeliverMassActionTest extends TestCase
{
    use RefreshDatabase;

    private function pendingService(): Service
    {
        return $this->createServiceModel($this->createCustomerModel()->id, Service::STATUS_PENDING);
    }

    private function massAction(string $action, Service $service, array $permissions): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => $action, 'ids' => (string) $service->id], $permissions);
    }

    public function test_mass_delivery_asks_for_the_permission_of_the_delivery(): void
    {
        $service = $this->pendingService();

        $this->assertSame(403, $this->massAction('deliver', $service, ['admin.manage_services'])->status());

        $service->refresh();
        $this->assertSame(Service::STATUS_PENDING, $service->status);
        $this->assertSame(0, (int) $service->delivery_attempts);
    }

    public function test_mass_delivery_still_asks_for_the_permission_of_the_services(): void
    {
        $service = $this->pendingService();

        $this->massAction('deliver', $service, ['admin.deliver_services'])->assertForbidden();

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
    }

    public function test_mass_delivery_provisions_the_services_with_both_permissions(): void
    {
        $service = $this->pendingService();

        $this->massAction('deliver', $service, ['admin.manage_services', 'admin.deliver_services'])->assertRedirect();

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_mass_delivery_only_provisions_pending_services(): void
    {
        $active = $this->createServiceModel($this->createCustomerModel()->id, Service::STATUS_ACTIVE);
        $attempts = (int) $active->fresh()->delivery_attempts;
        Event::fake([ServiceDelivered::class]);

        $this->massAction('deliver', $active, ['admin.show_services', 'admin.manage_services', 'admin.deliver_services'])->assertRedirect();

        $this->assertSame($attempts, (int) $active->fresh()->delivery_attempts);
        Event::assertNotDispatched(ServiceDelivered::class);
        $this->get(route('admin.services.index'))->assertOk()->assertSee(__('provisioning.admin.services.delivery.not_pending'));
    }

    public function test_the_other_mass_actions_only_ask_for_the_permission_of_the_services(): void
    {
        $service = $this->pendingService();

        $this->massAction('disable_suspension', $service, ['admin.manage_services'])->assertRedirect();

        $this->assertTrue((bool) $service->fresh()->getMetadata('disable_suspension'));
    }
}
