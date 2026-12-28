<?php

namespace Tests\Feature\Console;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\ServerlessProductType;
use Tests\TestCase;

class StockAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['ID', 'Offer', 'Recorded stock', 'Units in service', 'Gap', 'To check'];

    public function test_it_reports_the_units_of_each_offer_without_writing(): void
    {
        app('extension')->addProductType(new ServerlessProductType);
        $product = $this->automaticProduct(2);
        $quiet = $this->automaticProduct(7);
        $this->createProductModel('active', 9);

        // Recorded units.
        $this->service($product, ['status' => 'active', 'holds_stock' => true]);
        $this->service($product, ['status' => 'expired', 'holds_stock' => true]);
        $this->service($product, ['status' => 'expired', 'holds_stock' => false]);
        // Before the record: two running, one never delivered.
        $this->service($product, ['status' => 'active']);
        $this->service($product, ['status' => 'suspended']);
        $this->service($product, ['status' => 'pending']);
        $this->service($product, ['status' => 'suspended'])->attachMetadata('awaiting_delivery', '1');
        // Before the record, ended: given back, forced after an error, without server, deleted while running, cancelled.
        $this->logExpiration($this->service($product, ['status' => 'expired']));
        $this->service($product, ['status' => 'hidden']);
        $this->logExpiration($this->service($product, ['status' => 'expired', 'type' => ServerlessProductType::UUID]));
        $this->service($product, ['status' => 'active', 'deleted_at' => now()]);
        $this->service($product, ['status' => 'cancelled', 'is_cancelled' => true, 'cancelled_at' => now()]);

        $before = $this->snapshot();
        $this->artisan('services:stock-audit')
            ->expectsTable(self::HEADERS, [
                [$product->id, 'Test Product', 2, 3, 4, 1],
                [$quiet->id, 'Test Product', 7, 0, 0, 0],
            ])
            ->assertSuccessful();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_its_help_warns_about_the_full_read_of_the_action_logs(): void
    {
        $this->artisan('help', ['command_name' => 'services:stock-audit'])
            ->expectsOutputToContain('action_logs')
            ->assertSuccessful();
    }

    public function test_it_says_when_no_offer_uses_automatic_stock(): void
    {
        $this->createProductModel('active', 9);

        $this->artisan('services:stock-audit')
            ->expectsOutput('No offer uses automatic stock.')
            ->assertSuccessful();
    }

    private function automaticProduct(int $stock): Product
    {
        $product = $this->createProductModel('active', $stock);
        $product->attachMetadata('auto_stock', '1');

        return $product;
    }

    private function service(Product $product, array $state): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_PENDING);
        DB::table('services')->where('id', $service->id)->update(['product_id' => $product->id] + $state);

        return $service;
    }

    private function logExpiration(Service $service): void
    {
        ActionLog::log(ActionLog::SERVICE_EXPIRED, Service::class, $service->id, null, null, ['message' => 'Service expired']);
    }

    private function snapshot(): array
    {
        return array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), ['services', 'products', 'metadata', 'action_logs']);
    }
}
