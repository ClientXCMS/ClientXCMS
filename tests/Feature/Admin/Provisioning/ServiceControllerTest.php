<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Exceptions\ProductConfigNotFoundException;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Server;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceControllerTest extends TestCase
{
    const API_URL = 'admin/services';

    use RefreshDatabase;

    public function test_delete_service_can_cancel_only_linked_pending_invoice_items(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $pending = InvoiceItem::factory()->create();
        $pending->attachMetadata('services', '999999,'.$service->id.',999998');
        $delivered = InvoiceItem::factory()->create(['delivered_at' => now()]);
        $delivered->attachMetadata('services', (string) $service->id);
        $unrelated = InvoiceItem::factory()->create();
        $unrelated->attachMetadata('services', $service->id.'0');

        $this->performAdminAction('DELETE', self::API_URL.'/'.$service->id, [
            'cancel_invoice_item_delivery' => '1',
        ])->assertRedirect();

        $this->assertSoftDeleted($service);
        $this->assertNotNull($pending->fresh()->cancelled_at);
        $this->assertNull($delivered->fresh()->cancelled_at);
        $this->assertNull($unrelated->fresh()->cancelled_at);
    }

    public function test_delete_service_can_keep_invoice_item_delivery(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $item = InvoiceItem::factory()->create();
        $item->attachMetadata('services', (string) $service->id);

        $this->performAdminAction('DELETE', self::API_URL.'/'.$service->id, [
            'cancel_invoice_item_delivery' => '0',
        ])->assertRedirect();

        $this->assertSoftDeleted($service);
        $this->assertNull($item->fresh()->cancelled_at);
    }

    public function test_admin_service_index(): void
    {
        $request = $this->performAdminAction('GET', self::API_URL);
        $request->assertStatus(200);
    }

    public function test_admin_service_invalid_permission(): void
    {
        $request = $this->performAdminAction('GET', self::API_URL, [], ['admin.manage_products']);
        $request->assertStatus(403);
    }

    public function test_admin_service_valid_filter(): void
    {
        $this->seed(AdminSeeder::class);
        $response = $this->performAdminAction('GET', self::API_URL.'?filter[status]=active');
        $response->assertStatus(200);
    }

    public function test_admin_service_search(): void
    {
        $this->seed(AdminSeeder::class);
        $response = $this->performAdminAction('GET', self::API_URL.'?q=example');
        $response->assertStatus(200);
    }

    public function test_admin_service_get(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $id = $this->createServiceModel($customer->id)->id;
        $response = $this->performAdminAction('GET', self::API_URL.'/'.$id);
        $response->assertStatus(200);
    }

    public function test_admin_service_update(): void
    {
        $this->seed(AdminSeeder::class);
        $this->seed(\Database\Seeders\ServerSeeder::class);
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $id = $this->createServiceModel($customer->id)->id;
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$id, [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'active',
            'currency' => 'USD',
            'product_id' => $product->id,
            'billing' => 'monthly',
            'server_id' => Server::factory()->create()->id,
            'pricing' => [
                'monthly' => [
                    'price' => 10,
                    'setup' => 0,
                ],
            ],
        ]);
        $response->assertStatus(302);
        $this->assertDatabaseHas('services', [
            'id' => $id,
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'active',
            'currency' => 'USD',
            'product_id' => $product->id,
            'billing' => 'monthly',
        ]);
    }

    public function test_admin_service_update_pricing_with_product(): void
    {
        $this->seed(AdminSeeder::class);
        $this->seed(\Database\Seeders\ServerSeeder::class);
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $service = $this->createServiceModel($customer->id);
        $id = $service->id;
        $service->update(['product_id' => $product->id]);
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$id, [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'active',
            'currency' => 'USD',
            'product_id' => $product->id,
            'billing' => 'monthly',
            'server_id' => Server::factory()->create()->id,
            'pricing' => [
                'monthly' => [
                    'price' => 10,
                    'setup' => 0,
                ],
            ],
        ]);
        $response->assertStatus(302);
        $this->assertDatabaseMissing('pricings', [
            'related_id' => $id,
            'related_type' => 'service',
            'monthly' => 10,
            'setup_monthly' => null,
        ]);
        $this->assertDatabaseHas('pricings', [
            'related_id' => $product->id,
            'related_type' => 'product',
            'monthly' => 10,
            'setup_monthly' => null,
        ]);
        $this->assertEquals($service->refresh()->getBillingPrice()->price, 10);
        $this->assertEquals($service->refresh()->getBillingPrice()->setup, 0);
    }

    public function test_admin_service_update_pricing_with_custom_pricing()
    {
        $this->seed(AdminSeeder::class);
        $this->seed(\Database\Seeders\ServerSeeder::class);
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $service = $this->createServiceModel($customer->id);
        $id = $service->id;
        $service->update(['product_id' => null]);
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$id, [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'active',
            'currency' => 'USD',
            'product_id' => 'none',
            'billing' => 'monthly',
            'server_id' => Server::factory()->create()->id,
            'pricing' => [
                'monthly' => [
                    'price' => 50,
                    'setup' => 0,
                ],
            ],
        ]);
        $response->assertStatus(302);
        $this->assertDatabaseHas('pricings', [
            'related_id' => $id,
            'related_type' => 'service',
            'monthly' => 50,
            'setup_monthly' => 0,
        ]);
    }

    public function test_admin_service_update_with_wrong_permission(): void
    {
        $this->seed(AdminSeeder::class);
        $this->seed(\Database\Seeders\ServerSeeder::class);
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $id = $this->createServiceModel($customer->id)->id;
        $response = $this->performAdminAction('PUT', self::API_URL.'/'.$id, [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'active',
            'currency' => 'USD',
            'product_id' => $product->id,
            'billing' => 'monthly',
            'server_id' => Server::factory()->create()->id,
            'pricing' => [
                'monthly' => [
                    'price' => 10,
                    'setup' => 0,
                ],
            ],
        ], ['admin.manage_products']);
        $response->assertStatus(403);
    }

    public function test_admin_service_create_show(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $response = $this->performAdminAction('GET', self::API_URL.'/create');
        $response->assertStatus(200);
    }

    public function test_admin_service_create_part_without_product(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $response = $this->performAdminAction('GET', self::API_URL.'/create?customer_id='.$customer->id.'&product_id=none&type=none');
        $response->assertStatus(200);
    }

    public function test_admin_service_create_part_with_selected_customer(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $response = $this->performAdminAction('GET', self::API_URL.'/create?customer_id='.$customer->id);
        $response->assertStatus(200);
        $response->assertSee($customer->first_name);
    }

    public function test_admin_service_create_part_with_product(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $response = $this->performAdminAction('GET', self::API_URL.'/create?customer_id='.$customer->id);
        $response->assertStatus(200);
        $response = $this->performAdminAction('GET', self::API_URL.'/create?customer_id='.$customer->id.'&product_id='.$product->id.'&type=none');
        $response->assertStatus(200);
    }

    public function test_admin_service_create_part_hides_an_unexpected_server_lookup_failure(): void
    {
        $response = $this->createPartWithFailingServerLookup(new \RuntimeException('SQLSTATE[HY000] /srv/app/storage'));

        $this->assertStringNotContainsString('SQLSTATE', (string) session('error'));
        $response->assertSessionHas('error', __('global.unexpected_error'));
    }

    public function test_admin_service_create_part_explains_a_missing_product_configuration(): void
    {
        $this->createPartWithFailingServerLookup(new ProductConfigNotFoundException('No recording config found for product Test Product'))
            ->assertSessionHas('error', 'No recording config found for product Test Product');
    }

    private function createPartWithFailingServerLookup(\Exception $failure)
    {
        config()->set('app.debug', false);
        $driver = new RecordingServerType;
        $driver->lookupFailure = $failure;
        app('extension')->addProductType(new RecordingProductType($driver));
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $product->update(['type' => RecordingServerType::UUID]);

        return $this->performAdminAction('GET', self::API_URL.'/create?customer_id='.$customer->id.'&product_id='.$product->id.'&type='.RecordingServerType::UUID);
    }

    public function test_admin_service_store_without_product(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $response = $this->performAdminAction('POST', self::API_URL, [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'active',
            'currency' => 'USD',
            'product_id' => 'none',
            'billing' => 'monthly',
            'server_id' => Server::factory()->create()->id,
            'create' => true,
            'pricing' => [
                'monthly' => [
                    'price' => 10,
                    'setup' => 0,
                ],
            ],
        ]);
        $this->assertDatabaseHas('services', [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'pending',
            'currency' => 'USD',
            'product_id' => null,
            'billing' => 'monthly',
        ]);
        $service = \App\Models\Provisioning\Service::where('name', 'test 2')->first();

        $this->assertDatabaseHas('pricings', [
            'related_id' => $service->id,
            'related_type' => 'service',
            'monthly' => 10,
            'setup_monthly' => 0,
        ]);
    }

    private function storeToCreate(array $permissions): array
    {
        $customer = $this->createCustomerModel();
        $response = $this->performAdminAction('POST', self::API_URL, [
            'name' => 'Manual service',
            'customer_id' => $customer->id,
            'type' => 'none',
            'currency' => 'USD',
            'product_id' => 'none',
            'server_id' => 'none',
            'billing' => 'monthly',
            'create' => true,
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ], $permissions);

        return [$response, \App\Models\Provisioning\Service::where('customer_id', $customer->id)->first()];
    }

    public function test_admin_service_store_to_create_without_the_delivery_permission_leaves_it_pending(): void
    {
        [$response, $service] = $this->storeToCreate(['admin.manage_services']);

        $this->assertNotNull($service);
        $this->assertNull($service->getMetadata('must_created_manually'));
        $this->artisan('invoices:delivery');
        $this->assertSame(\App\Models\Provisioning\Service::STATUS_PENDING, $service->fresh()->status);
        $response->assertRedirect()->assertSessionHas('success', __('provisioning.admin.services.create.created_pending'));
    }

    public function test_admin_service_store_to_create_is_provisioned_with_the_delivery_permission(): void
    {
        [$response, $service] = $this->storeToCreate(['admin.manage_services', 'admin.deliver_services']);

        $response->assertSessionHas('success', __('provisioning.admin.services.create.created'));
        $this->assertNotNull($service);
        $this->artisan('invoices:delivery');
        $this->assertSame(\App\Models\Provisioning\Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_admin_service_store_with_product(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $product = $this->createProductModel();
        $response = $this->performAdminAction('POST', self::API_URL, [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'active',
            'currency' => 'USD',
            'product_id' => $product->id,
            'billing' => 'monthly',
            'create' => true,
            'server_id' => Server::factory()->create()->id,
            'pricing' => [
                'monthly' => [
                    'price' => 10,
                    'setup' => 0,
                ],
            ],
        ]);
        $this->assertDatabaseHas('services', [
            'name' => 'test 2',
            'customer_id' => $customer->id,
            'type' => 'none',
            'status' => 'pending',
            'currency' => 'USD',
            'product_id' => $product->id,
            'billing' => 'monthly',
        ]);
        $service = \App\Models\Provisioning\Service::where('name', 'test 2')->first();

        $this->assertDatabaseHas('pricings', [
            'related_id' => $service->id,
            'related_type' => 'service',
            'monthly' => 10,
            'setup_monthly' => 0,
        ]);
    }

    public function test_admin_service_show_no_product(): void
    {
        $this->seed(AdminSeeder::class);
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $response = $this->performAdminAction('GET', self::API_URL.'/'.$service->id);
        $response->assertStatus(200);
    }
}
