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

    public function test_the_activation_hint_is_visible_text_tied_to_the_status_field(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->performAdminAction('GET', route('admin.services.show', $service), [], self::EDITOR)->assertOk()
            ->assertSee('aria-describedby="status-help"', false)
            ->assertSeeInOrder(['<p id="status-help"', __('provisioning.admin.services.show.activate_requires_delivery'), '</p>'], false)
            ->assertDontSee('aria-label="'.e(__('provisioning.admin.services.show.activate_requires_delivery')).'"', false);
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

    private function act(Service $service, string $action, array $data = []): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => $action]), $data, self::EDITOR);
    }

    public function test_a_service_that_was_never_delivered_cannot_be_suspended_then_reactivated(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->act($service, 'suspend');
        $this->act($service, 'unsuspend');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
        $this->assertNull($service->fresh()->suspended_at);
    }

    public function test_restoring_a_cancelled_pending_service_brings_it_back_to_pending(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->act($service, 'cancel_delivery');
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->act($service, 'cancel');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
        $this->assertNull($service->fresh()->cancelled_at);
    }

    public function test_restoring_an_end_of_period_cancellation_keeps_the_status_of_the_service(): void
    {
        $pending = $this->serviceWithStatus(Service::STATUS_PENDING);
        $active = $this->serviceWithStatus(Service::STATUS_ACTIVE);

        foreach ([$pending, $active] as $service) {
            $this->act($service, 'cancel', ['expiration' => 'end_of_period']);
            $this->assertNotNull($service->fresh()->cancelled_at);
            $this->act($service, 'cancel');
            $this->assertNull($service->fresh()->cancelled_at);
        }

        $this->assertSame(Service::STATUS_PENDING, $pending->fresh()->status);
        $this->assertSame(Service::STATUS_ACTIVE, $active->fresh()->status);
    }

    public function test_reactivating_a_pending_service_leaves_it_pending(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->act($service, 'unsuspend');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
    }

    public function test_a_pending_service_suspended_by_editing_goes_back_to_pending_when_reactivated(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->editStatus($service, Service::STATUS_SUSPENDED, self::EDITOR)->assertRedirect();
        $this->act($service, 'unsuspend');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
    }

    public function test_a_pending_service_that_went_through_another_status_goes_back_to_pending_when_reactivated(): void
    {
        $expired = $this->serviceWithStatus(Service::STATUS_PENDING);
        $hidden = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->act($expired, 'expire');
        $this->editStatus($expired, Service::STATUS_SUSPENDED, self::EDITOR)->assertRedirect();
        $this->act($expired, 'unsuspend');
        $this->editStatus($hidden, Service::STATUS_HIDDEN, self::EDITOR)->assertRedirect();
        $this->editStatus($hidden, Service::STATUS_CANCELLED, self::EDITOR)->assertRedirect();
        $this->act($hidden, 'cancel');

        $this->assertSame(Service::STATUS_PENDING, $expired->fresh()->status);
        $this->assertSame(Service::STATUS_PENDING, $hidden->fresh()->status);
    }

    public function test_a_pending_service_cancelled_by_editing_goes_back_to_pending_when_restored(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);

        $this->editStatus($service, Service::STATUS_CANCELLED, self::EDITOR)->assertRedirect();
        $this->assertNotNull($service->fresh()->cancelled_at);
        $this->act($service, 'cancel');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
    }

    public function test_a_pending_service_cancelled_by_the_scheduler_goes_back_to_pending_when_restored(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);
        $this->act($service, 'cancel', ['expiration' => 'end_of_period']);
        Service::whereKey($service->id)->update(['cancelled_at' => now()->subMinute()]);

        $this->artisan('services:expire');
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->act($service, 'cancel');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
    }

    public function test_a_service_delivered_after_a_cancelled_delivery_is_restored_as_active(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_PENDING);
        $this->act($service, 'cancel_delivery');
        $this->editStatus($service, Service::STATUS_PENDING, self::EDITOR)->assertRedirect();
        $this->performAdminAction('POST', route('admin.services.delivery', $service), [], self::DELIVERER);
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);

        $this->act($service, 'cancel', ['expiration' => 'now']);
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->act($service, 'cancel');

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_an_active_service_can_still_be_suspended_and_reactivated(): void
    {
        $service = $this->serviceWithStatus(Service::STATUS_ACTIVE);

        $this->act($service, 'suspend');
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        $this->act($service, 'unsuspend');

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }
}
