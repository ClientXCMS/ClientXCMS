<?php

namespace Tests\Feature\Services;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Exceptions\ExternalApiException;
use App\Models\Account\Customer;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Account\AccountDeletionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Fixtures\ServerlessProductType;
use Tests\TestCase;

class ServiceStockReturnTest extends TestCase
{
    use RefreshDatabase;

    private RecordingServerType $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Carbon::setTestNow('2026-12-24 12:00:00');
        $this->driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($this->driver));
        app('extension')->addProductType(new ServerlessProductType);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, bool}> product type, server call fails */
    public static function serverCases(): array
    {
        return [
            'server answers' => [RecordingServerType::UUID, false],
            'server fails' => [RecordingServerType::UUID, true],
            'no server' => [ServerlessProductType::UUID, false],
        ];
    }

    #[DataProvider('serverCases')]
    public function test_a_forced_expiration_gives_the_unit_back(string $type, bool $serverFails): void
    {
        $service = $this->deliveredService($type);
        $this->assertStock(4, $service);
        $this->failServer($serverFails);

        $service->expire(true);

        $this->assertSame(Service::STATUS_EXPIRED, $service->fresh()->status);
        $this->assertStock(5, $service);
    }

    #[DataProvider('serverCases')]
    public function test_a_due_cancellation_gives_the_unit_back(string $type, bool $serverFails): void
    {
        $service = $this->deliveredService($type);
        $this->failServer($serverFails);
        $service->cancel('asked by the customer', now()->addDay(), false);
        $this->assertStock(4, $service);

        Carbon::setTestNow(now()->addDays(2));
        $this->artisan('services:expire')->assertSuccessful();

        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->assertStock(5, $service);
    }

    public function test_an_immediate_cancellation_gives_the_unit_back(): void
    {
        $service = $this->deliveredService();

        $service->cancel('asked by the customer', now(), true);

        $this->assertStock(5, $service);
    }

    public function test_a_failed_expiration_that_leaves_the_service_running_keeps_the_unit(): void
    {
        $service = $this->deliveredService();
        $this->failServer(true);

        $service->expire();

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertStock(4, $service);
    }

    public function test_a_status_edited_to_expired_gives_the_unit_back(): void
    {
        $service = $this->deliveredService();

        $service->fill(['status' => Service::STATUS_EXPIRED])->save();

        $this->assertStock(5, $service);
    }

    public function test_deleting_a_running_service_gives_the_unit_back(): void
    {
        $service = $this->deliveredService();

        $service->delete();

        $this->assertStock(5, $service);
    }

    public function test_deleting_a_service_from_the_admin_gives_one_unit_back(): void
    {
        $service = $this->deliveredService();

        $this->performAdminAction('DELETE', route('admin.services.destroy', $service));

        $this->assertSoftDeleted($service);
        $this->assertStock(5, $service);
    }

    public function test_deleting_the_server_gives_the_units_of_its_services_back(): void
    {
        $server = Server::factory()->create();
        $service = $this->deliveredService();
        $service->update(['server_id' => $server->id]);

        $server->delete();

        $this->assertSoftDeleted($service);
        $this->assertStock(5, $service);
    }

    public function test_deleting_the_customer_gives_the_units_of_its_services_back(): void
    {
        $service = $this->deliveredService();

        app(AccountDeletionService::class)->delete($service->customer, true);

        $this->assertSoftDeleted($service);
        $this->assertStock(5, $service);
    }

    public function test_a_cancelled_service_that_later_expires_gives_one_unit_back(): void
    {
        $service = $this->deliveredService();
        $service->cancel('asked by the customer', now(), true);
        $this->artisan('services:expire')->assertSuccessful();

        // The scheduled task suspends then expires a cancelled service once its paid period is over.
        Carbon::setTestNow(now()->addDays(60));
        $this->artisan('services:expire')->assertSuccessful();
        $this->artisan('services:expire')->assertSuccessful();

        $this->assertSame(Service::STATUS_EXPIRED, $service->fresh()->status);
        $this->assertStock(5, $service);
    }

    public function test_two_copies_of_a_service_that_end_give_one_unit_back(): void
    {
        $service = $this->deliveredService();
        $first = Service::find($service->id);
        $second = Service::find($service->id);

        $first->expire(true);
        $second->markAsCancelled();

        $this->assertStock(5, $service);
    }

    public function test_a_service_never_delivered_gives_nothing_back(): void
    {
        $expired = $this->serviceFor(RecordingServerType::UUID);
        $expired->expire(true);
        $suspended = $this->serviceFor(RecordingServerType::UUID, $expired->product);
        $suspended->suspend('review', false);
        $suspended->markAsCancelled();
        $deleted = $this->serviceFor(RecordingServerType::UUID, $expired->product);
        $deleted->delete();

        $this->assertStock(5, $expired);
    }

    public function test_a_service_put_back_in_service_takes_a_unit_again(): void
    {
        $service = $this->deliveredService();
        $service->cancel('mistake', now(), true);
        $this->assertStock(5, $service);

        $service->uncancel();
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertStock(4, $service);

        $service->expire(true);
        $this->assertStock(5, $service);

        $service->renew();
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertStock(4, $service);
    }

    public function test_a_cancelled_service_suspended_then_renewed_takes_a_unit_again(): void
    {
        $service = $this->deliveredService();
        $service->cancel('mistake', now(), true);
        $this->artisan('services:expire')->assertSuccessful();
        Carbon::setTestNow(now()->addDays(32));
        $this->artisan('services:expire')->assertSuccessful();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        $this->assertStock(5, $service);

        $service->fresh()->unsuspend();

        $this->assertStock(4, $service);
    }

    public function test_a_suspension_does_not_move_the_stock(): void
    {
        $service = $this->deliveredService();

        $service->suspend('late payment', false);
        $this->assertStock(4, $service);
        $service->unsuspend();

        $this->assertStock(4, $service);
    }

    public function test_a_repeated_delivery_takes_one_unit(): void
    {
        $service = $this->deliveredService('none');
        $service->status = Service::STATUS_PENDING;
        $service->save();

        $service->deliver();

        $this->assertStock(4, $service);
    }

    public function test_a_service_delivered_before_the_record_existed_gives_one_unit_back(): void
    {
        $service = $this->deliveredService();
        $this->forgetRecord($service);

        $service->expire(true);
        $service->fresh()->delete();

        $this->assertStock(5, $service);
    }

    public function test_a_service_ended_before_the_record_existed_does_not_move_the_stock(): void
    {
        $expired = $this->deliveredService();
        $expired->expire(true);
        $cancelled = $this->deliveredService(RecordingServerType::UUID, $expired->product);
        $cancelled->markAsCancelled();
        $this->forgetRecord($expired);
        $this->forgetRecord($cancelled);
        $this->assertStock(5, $expired);

        $expired->fresh()->update(['status' => Service::STATUS_HIDDEN]);
        $cancelled->fresh()->suspend('period over', false);
        $cancelled->fresh()->expire(true);

        $this->assertStock(5, $expired);
    }

    public function test_a_cancellation_waiting_for_the_scheduled_task_gives_one_unit_back(): void
    {
        $service = $this->deliveredService();
        $this->forgetRecord($service);
        DB::table('services')->where('id', $service->id)->update([
            'status' => Service::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancelled_reason' => 'asked by the customer',
        ]);

        $this->artisan('services:expire')->assertSuccessful();
        $this->artisan('services:expire')->assertSuccessful();

        $this->assertStock(5, $service);
    }

    public function test_a_service_activated_without_delivery_takes_nothing(): void
    {
        $service = $this->serviceFor(RecordingServerType::UUID);

        $service->update(['status' => Service::STATUS_ACTIVE]);

        $this->assertStock(5, $service);
    }

    public function test_an_ended_service_set_back_to_pending_takes_a_unit_only_on_delivery(): void
    {
        $service = $this->deliveredService('none');
        $service->expire(true);
        $service->update(['status' => Service::STATUS_PENDING]);
        $this->assertStock(5, $service);

        $service->deliver();

        $this->assertStock(4, $service);
    }

    public function test_the_stock_record_stays_out_of_the_serialised_service(): void
    {
        $this->assertArrayNotHasKey('holds_stock', $this->deliveredService()->fresh()->toArray());
    }

    public function test_an_offer_without_automatic_stock_only_counts_deliveries(): void
    {
        $product = $this->product(RecordingServerType::UUID, 5, false);
        $service = $this->deliveredService(RecordingServerType::UUID, $product);
        $service->cancel('mistake', now(), true);
        $this->assertStock(4, $service);

        $service->uncancel();

        $this->assertStock(4, $service);
    }

    public function test_unlimited_and_sold_out_offers_keep_their_stock_value(): void
    {
        foreach ([Product::UNLIMITED_STOCK, 0] as $stock) {
            $service = $this->deliveredService(RecordingServerType::UUID, $this->product(RecordingServerType::UUID, $stock));
            $this->assertStock($stock, $service);

            $service->expire(true);

            $this->assertStock($stock, $service);
        }
    }

    public function test_an_offer_made_unlimited_after_a_delivery_stays_unlimited(): void
    {
        $service = $this->deliveredService();
        Product::whereKey($service->product_id)->update(['stock' => Product::UNLIMITED_STOCK]);

        $service->expire(true);

        $this->assertStock(Product::UNLIMITED_STOCK, $service);
    }

    public function test_a_stock_move_applies_to_the_stored_value(): void
    {
        $product = $this->product(RecordingServerType::UUID, 5);
        Product::retrieved(function (Product $read) use ($product) {
            if ($read->id === $product->id) {
                DB::table('products')->where('id', $product->id)->increment('stock', 10);
            }
        });

        $this->assertTrue(Product::addStock($product->id));

        $this->assertSame(16, (int) DB::table('products')->where('id', $product->id)->value('stock'));
    }

    /** @return array<string, array{int, bool, int, bool, int, int, int, int}> old stock, old automatic, new stock, new automatic, then both stocks after the change and after the end */
    public static function offerChanges(): array
    {
        return [
            'between automatic offers' => [5, true, 3, true, 5, 2, 5, 3],
            'to an unlimited offer' => [5, true, -1, true, 5, -1, 5, -1],
            'from an unlimited offer' => [-1, true, 3, true, -1, 2, -1, 3],
            'to a sold out offer' => [5, true, 0, true, 5, 0, 5, 0],
            'from an offer without automatic stock' => [5, false, 3, true, 4, 2, 4, 3],
        ];
    }

    #[DataProvider('offerChanges')]
    public function test_an_upgrade_moves_the_unit_to_the_new_offer(int $oldStock, bool $oldAuto, int $newStock, bool $newAuto, int $oldAfter, int $newAfter, int $oldEnd, int $newEnd): void
    {
        $old = $this->product('none', $oldStock, $oldAuto);
        $new = $this->product('none', $newStock, $newAuto);
        $service = $this->deliveredService('none', $old);
        $upgrade = $this->upgrade($service, $new);

        $this->assertTrue($upgrade->deliver()->success);
        $upgrade->fresh()->deliver();
        $this->assertStocks($oldAfter, $old, $newAfter, $new);

        $service->fresh()->expire(true);
        $this->assertStocks($oldEnd, $old, $newEnd, $new);
    }

    public function test_an_offer_changed_with_other_fields_moves_one_unit(): void
    {
        [$old, $new] = [$this->product('none', 5), $this->product('none', 3)];
        $service = $this->deliveredService('none', $old);
        $service->suspend('late payment', false);
        $service->update(['cancelled_at' => now()->addDay()]);

        // The observer saves the service again while it handles this update.
        $service->update(['product_id' => $new->id, 'status' => Service::STATUS_ACTIVE, 'expires_at' => now()->addYear()]);

        $this->assertStocks(5, $old, 2, $new);
    }

    public function test_two_copies_of_a_service_changing_offer_move_one_unit(): void
    {
        [$old, $new] = [$this->product('none', 5), $this->product('none', 3)];
        $service = $this->deliveredService('none', $old);
        [$first, $second, $third] = [Service::find($service->id), Service::find($service->id), Service::find($service->id)];

        $first->update(['product_id' => $new->id]);
        $second->update(['product_id' => $new->id]);
        $this->assertStocks(5, $old, 2, $new);
        $third->expire(true);

        $this->assertStocks(5, $old, 3, $new);
    }

    public function test_two_copies_changing_offer_at_the_same_time_count_one_sale(): void
    {
        [$old, $new] = [$this->product('none', 5), $this->product('none', 3, false)];
        $service = $this->deliveredService('none', $old);
        [$first, $second] = [Service::find($service->id), Service::find($service->id)];

        // Both copies move the unit before either of them is saved.
        $first->fill(['product_id' => $new->id])->moveStockUnitToNewOffer();
        $second->fill(['product_id' => $new->id])->moveStockUnitToNewOffer();

        $this->assertStocks(5, $old, 2, $new);
    }

    public function test_changing_the_offer_of_a_service_ended_before_the_record_existed_keeps_it_unrecorded(): void
    {
        $service = $this->deliveredService('none');
        $service->expire(true);
        $this->forgetRecord($service);

        $service->update(['product_id' => $this->product('none', 3)->id]);

        $this->assertNull($service->fresh()->holds_stock);
    }

    public function test_an_offer_changed_as_the_service_ends_takes_nothing(): void
    {
        [$old, $new] = [$this->product('none', 5), $this->product('none', 3, false)];
        $service = $this->deliveredService('none', $old);

        $service->update(['product_id' => $new->id, 'status' => Service::STATUS_EXPIRED]);

        $this->assertStocks(5, $old, 3, $new);
    }

    public function test_an_undelivered_service_changing_offer_moves_nothing(): void
    {
        [$old, $new] = [$this->product('none', 5), $this->product('none', 3)];
        $pending = $this->serviceFor('none', $old);
        $suspended = $this->serviceFor('none', $old);
        $suspended->suspend('review', false);

        $pending->update(['product_id' => $new->id]);
        $suspended->update(['product_id' => $new->id]);

        $this->assertStocks(5, $old, 3, $new);
    }

    private function upgrade(Service $service, Product $new): Upgrade
    {
        return Upgrade::create([
            'customer_id' => $service->customer_id,
            'service_id' => $service->id,
            'old_product_id' => $service->product_id,
            'new_product_id' => $new->id,
        ]);
    }

    private function assertStocks(int $oldStock, Product $old, int $newStock, Product $new): void
    {
        $stocks = DB::table('products')->pluck('stock', 'id');
        $this->assertSame([$oldStock, $newStock], [(int) $stocks[$old->id], (int) $stocks[$new->id]]);
    }

    private function product(string $type, int $stock, bool $automatic = true): Product
    {
        $product = $this->createProductModel('active', $stock);
        $product->update(['type' => $type]);
        if ($automatic) {
            $product->attachMetadata('auto_stock', '1');
        }

        return $product;
    }

    private function serviceFor(string $type, ?Product $product = null): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_PENDING);
        $service->update(['type' => $type, 'product_id' => ($product ?? $this->product($type, 5))->id]);

        return $service->fresh();
    }

    private function deliveredService(string $type = RecordingServerType::UUID, ?Product $product = null): Service
    {
        $service = $this->serviceFor($type, $product);
        // deliver() refuses the test types, which are built on the "none" server type.
        if ($type === 'none') {
            $service->deliver();
        } else {
            $service->markDelivered(new ServiceStateChangeDTO($service, true, 'Delivered'));
            $service->save();
        }
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);

        return $service;
    }

    private function failServer(bool $fails): void
    {
        $this->driver->expireFailure = $fails ? new ExternalApiException('Server unreachable') : null;
    }

    private function forgetRecord(Service $service): void
    {
        DB::table('services')->where('id', $service->id)->update(['holds_stock' => null]);
        $service->refresh();
    }

    private function assertStock(int $expected, Service $service): void
    {
        $this->assertSame($expected, (int) DB::table('products')->where('id', $service->product_id)->value('stock'));
    }
}
