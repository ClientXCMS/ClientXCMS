<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\RecordingImportService;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceCreateSubheadingTest extends TestCase
{
    use RefreshDatabase;

    private const EDITOR = ['admin.manage_services', 'admin.show_services'];

    private const DELIVERER = ['admin.manage_services', 'admin.show_services', 'admin.deliver_services'];

    private function importableProduct(): Product
    {
        $driver = new RecordingServerType;
        $driver->importer = new RecordingImportService;
        app('extension')->addProductType(new RecordingProductType($driver));
        $product = $this->createProductModel();
        $product->update(['type' => RecordingServerType::UUID]);

        return $product;
    }

    public function test_the_subheading_mentions_the_import_only_to_staff_who_are_offered_it(): void
    {
        $product = $this->importableProduct();
        $url = route('admin.services.create', ['customer_id' => Customer::factory()->create()->id, 'product_id' => $product->id, 'type' => RecordingServerType::UUID]);

        $this->performAdminAction('GET', $url, [], self::EDITOR)->assertOk()
            ->assertDontSee(__('provisioning.admin.services.create.subheading'))
            ->assertSeeInOrder([__('provisioning.admin.services.create.title'), '<p', __('provisioning.admin.services.create.new'), '</p>'], false);
        $this->performAdminAction('GET', $url, [], self::DELIVERER)->assertOk()
            ->assertSee(__('provisioning.admin.services.create.subheading'));
    }

    public function test_the_subheading_does_not_mention_the_import_before_a_product_is_chosen(): void
    {
        $this->performAdminAction('GET', route('admin.services.create'), [], self::DELIVERER)->assertOk()
            ->assertDontSee(__('provisioning.admin.services.create.subheading'))
            ->assertSeeInOrder([__('provisioning.admin.services.create.title'), '<p', __('provisioning.admin.services.create.new'), '</p>'], false);
    }
}
