<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Contracts\Store\ProductDataInterface;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Fixtures\RefusingDeliveryServerType;
use Tests\TestCase;

class RefusedActionMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $data = $this->createStub(ProductDataInterface::class);
        $data->method('validate')->willReturn([]);
        $data->method('parameters')->willReturn([]);
        app('extension')->addProductType(new RecordingProductType(new RefusingDeliveryServerType, $data));
    }

    public function test_an_upgrade_refused_by_the_server_is_announced_with_its_reason(): void
    {
        [$service, $new] = $this->upgradableService(RecordingServerType::UUID);

        $this->upgrade($service, $new->id)->assertRedirect(route('admin.services.show', $service))
            ->assertSessionMissing('success')
            ->assertSessionHas('error', __('provisioning.admin.services.upgrade.failed', ['error' => RefusingDeliveryServerType::REASON]));

        $this->assertNotSame($new->id, $service->fresh()->product_id);
        $this->assertFalse($service->upgrades()->sole()->upgraded);
    }

    public function test_the_reason_of_a_refused_upgrade_is_read_without_the_query_of_an_address(): void
    {
        app('extension')->addProductType(new RecordingProductType(new RefusingDeliveryServerType('Quota reached at https://panel.example.com/api?key=x7Kq2')));
        [$service, $new] = $this->upgradableService(RecordingServerType::UUID);

        $this->upgrade($service, $new->id)
            ->assertSessionHas('error', __('provisioning.admin.services.upgrade.failed', ['error' => 'Quota reached at https://panel.example.com/api']));
    }

    public function test_an_upgrade_accepted_by_the_server_is_announced_as_done(): void
    {
        [$service, $new] = $this->upgradableService('none');

        $this->upgrade($service, $new->id)->assertSessionMissing('error')->assertSessionHas('success', __('provisioning.admin.services.upgrade.success'));

        $this->assertSame($new->id, $service->fresh()->product_id);
    }

    public function test_a_created_service_that_could_not_be_delivered_is_announced_with_its_reason(): void
    {
        $response = $this->createFromForm(['admin.manage_services', 'admin.deliver_services']);

        $service = Service::where('name', 'Manual service')->sole();
        $this->assertSame([Service::STATUS_PENDING, RefusingDeliveryServerType::REASON], [$service->status, $service->delivery_errors]);
        $response->assertRedirect(route('admin.services.show', $service->id))->assertSessionMissing('success')
            ->assertSessionHas('error', __('provisioning.admin.services.create.not_delivered', ['error' => $service->delivery_errors]));
    }

    public function test_a_service_created_without_the_delivery_permission_is_only_announced_as_pending(): void
    {
        $this->createFromForm(['admin.manage_services'])->assertSessionMissing('error')
            ->assertSessionHas('success', __('provisioning.admin.services.create.created_pending'));
    }

    private function upgradableService(string $type): array
    {
        [$old, $new] = [$this->createProductModel('active', 1, ['monthly' => 10]), $this->createProductModel('active', 1, ['monthly' => 50])];
        $old->update(['type' => $type]);
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->forceFill(['type' => $type, 'product_id' => $old->id, 'billing' => 'monthly', 'server_id' => Server::factory()->create()->id])->saveQuietly();

        return [$service, $new];
    }

    private function upgrade(Service $service, int $productId): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.upgrade', $service), ['product_id' => $productId, 'type' => 'no_invoice']);
    }

    private function createFromForm(array $permissions): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.store'), [
            'name' => 'Manual service', 'customer_id' => $this->createCustomerModel()->id, 'type' => RecordingServerType::UUID, 'currency' => 'USD',
            'product_id' => 'none', 'server_id' => 'none', 'billing' => 'monthly', 'create' => true, 'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ], $permissions);
    }
}
