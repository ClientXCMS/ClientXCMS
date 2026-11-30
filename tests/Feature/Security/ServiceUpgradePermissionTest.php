<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Upgrading a service from the admin changes the service (and "no_invoice" skips
 * billing): read-only staff must not do it.
 */
class ServiceUpgradePermissionTest extends TestCase
{
    use RefreshDatabase;

    private function serviceWithUpgrade(): array
    {
        $customer = Customer::factory()->create();
        $old = $this->createProductModel('active', 1, ['monthly' => 10]);
        $new = $this->createProductModel('active', 1, ['monthly' => 500]);
        $service = $this->createServiceModel($customer->id);
        $service->product_id = $old->id;
        $service->billing = 'monthly';
        $service->save();

        return [$service, $old, $new];
    }

    public function test_read_only_staff_cannot_upgrade_a_service(): void
    {
        [$service, $old, $new] = $this->serviceWithUpgrade();

        $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $service->id]),
            ['product_id' => $new->id, 'type' => 'no_invoice'], ['admin.show_services'])->assertStatus(403);

        $this->assertSame($old->id, $service->fresh()->product_id);
        $this->assertSame(0, Upgrade::count());
    }

    public function test_staff_managing_services_can_upgrade_a_service(): void
    {
        [$service, , $new] = $this->serviceWithUpgrade();

        $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $service->id]),
            ['product_id' => $new->id, 'type' => 'no_invoice'], ['admin.show_services', 'admin.manage_services'])->assertRedirect();

        $this->assertSame($new->id, $service->fresh()->product_id);
    }
}
