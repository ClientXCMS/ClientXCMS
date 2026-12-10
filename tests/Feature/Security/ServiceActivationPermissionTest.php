<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\RecordingImportService;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceActivationPermissionTest extends TestCase
{
    use RefreshDatabase;

    private const EDITOR = ['admin.manage_services', 'admin.show_services'];

    private const DELIVERER = ['admin.manage_services', 'admin.show_services', 'admin.deliver_services'];

    private function serviceWithStatus(string $status): Service
    {
        return $this->createServiceModel(Customer::factory()->create()->id, $status);
    }

    private function editStatus(Service $service, string $status, array $permissions): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.services.update', $service), [
            'name' => 'Edited service',
            'customer_id' => $service->customer_id,
            'type' => 'none',
            'status' => $status,
            'currency' => 'USD',
            'product_id' => 'none',
            'server_id' => 'none',
            'billing' => 'monthly',
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ], $permissions);
    }

    public function test_staff_without_the_delivery_permission_cannot_activate_a_pending_service_by_editing_it(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $response = $this->editStatus($service, Service::STATUS_ACTIVE, self::EDITOR);

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
        $this->assertSame('Test Service', $service->fresh()->name);
        $this->assertSame(__('provisioning.admin.services.show.activate_requires_delivery'), $response->json('errors.status.0'));
    }

    public function test_staff_without_the_delivery_permission_cannot_activate_a_suspended_service_by_editing_it(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_SUSPENDED);

        $this->editStatus($service, Service::STATUS_ACTIVE, self::EDITOR);

        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
    }

    public function test_staff_with_the_delivery_permission_can_activate_a_pending_service_by_editing_it(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->editStatus($service, Service::STATUS_ACTIVE, self::DELIVERER)->assertRedirect();

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_staff_without_the_delivery_permission_still_edits_an_active_service(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_ACTIVE);

        $this->editStatus($service, Service::STATUS_ACTIVE, self::EDITOR)->assertRedirect();

        $this->assertSame('Edited service', $service->fresh()->name);
    }

    public function test_the_edit_form_keeps_the_active_status_of_an_active_service_for_any_editor(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_ACTIVE);

        $this->performAdminAction('GET', route('admin.services.show', $service), [], self::EDITOR)->assertOk()
            ->assertSee('<option value="active" selected', false);
    }

    public function test_the_edit_form_offers_the_active_status_only_to_staff_who_can_deliver(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);
        $url = route('admin.services.show', $service);

        $this->performAdminAction('GET', $url, [], self::EDITOR)->assertOk()
            ->assertDontSee('<option value="active"', false)
            ->assertSee(__('provisioning.admin.services.show.activate_requires_delivery'));
        $this->performAdminAction('GET', $url, [], self::DELIVERER)->assertOk()
            ->assertSee('<option value="active"', false)
            ->assertDontSee(__('provisioning.admin.services.show.activate_requires_delivery'));
    }

    private function importableProduct(RecordingImportService $importer): Product
    {
        $driver = new RecordingServerType;
        $driver->importer = $importer;
        app('extension')->addProductType(new RecordingProductType($driver));
        $product = $this->createProductModel();
        $product->update(['type' => RecordingServerType::UUID]);

        return $product;
    }

    private function import(Product $product, array $permissions): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.store'), [
            'name' => 'Imported service',
            'customer_id' => Customer::factory()->create()->id,
            'type' => RecordingServerType::UUID,
            'product_id' => $product->id,
            'server_id' => 'none',
            'currency' => 'USD',
            'billing' => 'monthly',
            'import' => true,
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ], $permissions);
    }

    public function test_staff_without_the_delivery_permission_cannot_import_a_service(): void
    {
        $importer = new RecordingImportService;
        $product = $this->importableProduct($importer);

        $response = $this->import($product, self::EDITOR);

        $this->assertSame(0, Service::where('name', 'Imported service')->count());
        $this->assertSame([], $importer->imported);
        $this->assertSame(403, $response->status());
    }

    public function test_staff_with_the_delivery_permission_imports_a_service(): void
    {
        $importer = new RecordingImportService;
        $product = $this->importableProduct($importer);

        $this->import($product, self::DELIVERER)->assertRedirect();

        $service = Service::where('name', 'Imported service')->first();
        $this->assertSame([$service->id], $importer->imported);
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
    }

    public function test_the_import_tab_is_shown_only_to_staff_who_can_deliver(): void
    {
        $product = $this->importableProduct(new RecordingImportService);
        $url = route('admin.services.create', ['customer_id' => Customer::factory()->create()->id, 'product_id' => $product->id, 'type' => RecordingServerType::UUID]);

        $this->performAdminAction('GET', $url, [], self::EDITOR)->assertOk()
            ->assertDontSee(RecordingImportService::FORM)
            ->assertDontSee('id="bar-import"', false);
        $this->performAdminAction('GET', $url, [], self::DELIVERER)->assertOk()
            ->assertSee(RecordingImportService::FORM)
            ->assertSee('id="bar-import"', false);
    }

    public function test_a_delivered_service_set_back_to_pending_is_not_provisioned_again_by_the_scheduler(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);
        $service->attachMetadata('must_created_manually', '1');
        $this->performAdminAction('POST', route('admin.services.delivery', $service), [], self::DELIVERER);
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);

        $this->editStatus($service, Service::STATUS_PENDING, self::EDITOR)->assertRedirect();
        $this->artisan('invoices:delivery');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
        $this->assertSame(1, $service->fresh()->delivery_attempts);
    }

    public function test_the_scheduler_retires_a_stale_manual_creation_flag_instead_of_provisioning_again(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_ACTIVE);
        $service->attachMetadata('must_created_manually', '1');

        $this->artisan('invoices:delivery');
        $this->editStatus($service, Service::STATUS_PENDING, self::EDITOR)->assertRedirect();
        $this->artisan('invoices:delivery');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
        $this->assertSame(0, (int) $service->fresh()->delivery_attempts);
    }
}
