<?php

namespace Tests\Feature\Services;

use App\Contracts\Store\ProductDataInterface;
use App\Events\Core\Service\ServiceDelivered;
use App\Events\Core\Service\ServiceDeliveryFailed;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Fixtures\RefusingDeliveryServerType;
use Tests\Fixtures\ThrowingProductType;
use Tests\TestCase;

class DeliveryFollowedByErrorTest extends TestCase
{
    use RefreshDatabase;

    private RefusingDeliveryServerType $driver;

    private Product $product;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Exceptions::fake();
        $this->driver = new RefusingDeliveryServerType(null);
        app('extension')->addProductType(new RecordingProductType($this->driver));
        $this->product = $this->createProductModel('active', 5);
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->service->forceFill(['type' => RecordingServerType::UUID, 'status' => Service::STATUS_PENDING, 'product_id' => $this->product->id])->saveQuietly();
        $this->service->attachMetadata('must_created_manually', '1');
        $this->service = $this->service->fresh();
    }

    #[DataProvider('errors')]
    public function test_a_created_account_is_recorded_and_not_created_again_when_an_error_follows(\Throwable $error): void
    {
        Event::listen(ServiceDelivered::class, fn () => throw $error);

        Artisan::call('invoices:delivery');
        Artisan::call('invoices:delivery');

        $stored = $this->service->fresh();
        $this->assertSame([Service::STATUS_ACTIVE, null, '0'], [$stored->status, $stored->delivery_errors, $stored->getMetadata('must_created_manually')]);
        $this->assertSame(1, $this->driver->created);
        $this->assertSame(4, $this->product->fresh()->stock);
        $this->assertSame(1, ActionLog::where('action', ActionLog::SERVICE_DELIVERED)->where('model_id', $stored->id)->count());
        Exceptions::assertReportedCount(1);
    }

    #[DataProvider('errors')]
    public function test_the_staff_is_told_that_the_service_is_delivered_when_an_error_follows(\Throwable $error): void
    {
        Event::listen(ServiceDelivered::class, fn () => throw $error);

        $this->performAdminAction('POST', route('admin.services.delivery', ['service' => $this->service]))
            ->assertSessionMissing('error')->assertSessionHas('success', __('provisioning.admin.services.delivery.success'));
    }

    public static function errors(): array
    {
        return ['exception' => [new \RuntimeException('Listener stopped')], 'error' => [new \TypeError('Listener stopped')]];
    }

    #[DataProvider('stepsAfterTheAccount')]
    public function test_a_created_account_is_recorded_whatever_step_stops_after_it(string $step): void
    {
        $stopped = 0;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($step, &$stopped) {
            if ($this->driver->created === 1 && str_starts_with($query->sql, $step) && $stopped++ === 0) {
                throw new \RuntimeException('Step stopped');
            }
        });

        Artisan::call('invoices:delivery');
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        Artisan::call('invoices:delivery');

        $stored = $this->service->fresh();
        $this->assertGreaterThan(0, $stopped);
        $this->assertSame([null, '0', 1], [$stored->delivery_errors, $stored->getMetadata('must_created_manually'), $this->driver->created]);
        Exceptions::assertReportedCount(1);
    }

    public static function stepsAfterTheAccount(): array
    {
        return [
            'stock' => ['update `products`'],
            'manual creation flag' => ['update `metadata`'],
            'journal' => ['insert into `action_logs`'],
        ];
    }

    public function test_a_service_created_by_the_staff_whose_delivery_stops_on_an_error_stays_pending_with_the_reason(): void
    {
        $data = $this->createStub(ProductDataInterface::class);
        $data->method('validate')->willReturn([]);
        $data->method('parameters')->willReturn([]);
        app('extension')->addProductType(new RecordingProductType(new RefusingDeliveryServerType(new \TypeError('Unexpected null')), $data));
        $this->product->forceFill(['type' => RecordingServerType::UUID])->saveQuietly();

        $this->performAdminAction('POST', route('admin.services.store'), [
            'customer_id' => $this->service->customer_id, 'type' => RecordingServerType::UUID, 'product_id' => $this->product->id,
            'name' => 'Created by the staff', 'billing' => 'monthly', 'currency' => 'EUR', 'server_id' => 'none', 'create' => true,
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ])->assertRedirect()->assertSessionHas('error', __('provisioning.admin.services.create.not_delivered', ['error' => __('global.unexpected_error')]));

        $stored = Service::where('name', 'Created by the staff')->sole();
        $this->assertSame([Service::STATUS_PENDING, __('global.unexpected_error')], [$stored->status, $stored->delivery_errors]);
    }

    public function test_the_service_is_already_recorded_when_the_others_are_told(): void
    {
        $status = null;
        Event::listen(ServiceDelivered::class, function (ServiceDelivered $event) use (&$status) {
            $status = Service::whereKey($event->service->id)->value('status');
        });

        $this->service->deliver();

        $this->assertSame(Service::STATUS_ACTIVE, $status);
    }

    public function test_an_error_during_a_delivery_is_kept_on_the_service_and_told_to_the_staff(): void
    {
        app('extension')->addProductType(new RecordingProductType(new RefusingDeliveryServerType(new \TypeError('Unexpected null at /srv/app'))));
        $event = null;
        Event::listen(ServiceDeliveryFailed::class, function (ServiceDeliveryFailed $failed) use (&$event) {
            $event = [$failed->dto->message, Service::whereKey($failed->service->id)->value('delivery_errors')];
            throw new \TypeError('Listener stopped');
        });

        $this->performAdminAction('POST', route('admin.services.delivery', ['service' => $this->service]))->assertRedirect()
            ->assertSessionMissing('success')->assertSessionHas('error', __('global.unexpected_error'));

        $stored = $this->service->fresh();
        $this->assertSame([Service::STATUS_PENDING, __('global.unexpected_error'), '1'], [$stored->status, $stored->delivery_errors, $stored->getMetadata('must_created_manually')]);
        $this->assertSame(1, (int) $stored->delivery_attempts);
        $this->assertSame([__('global.unexpected_error'), __('global.unexpected_error')], $event);
        Exceptions::assertReported(fn (\TypeError $e) => $e->getMessage() === 'Unexpected null at /srv/app');
    }

    public function test_an_invoice_line_whose_delivery_stops_on_an_error_is_told_to_the_staff(): void
    {
        $invoice = Invoice::factory()->create(['customer_id' => $this->service->customer_id, 'status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
        $item = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'service', 'delivered_at' => null]);
        $item->attachMetadata('services', (string) $this->service->id);
        app('extension')->addProductType(new ThrowingProductType(new \TypeError('Unexpected null')));
        $this->service->forceFill(['type' => (new ThrowingProductType(new \TypeError))->uuid()])->saveQuietly();

        $this->performAdminAction('POST', route('admin.invoices.deliver', ['invoice' => $invoice, 'invoiceItem' => $item]))->assertRedirect()->assertSessionHas('error', __('global.unexpected_error'));

        $this->assertSame(__('global.unexpected_error'), $this->service->fresh()->delivery_errors);
        $this->assertNull($item->fresh()->delivered_at);
    }

    public function test_a_service_without_a_server_module_says_so(): void
    {
        $this->service->forceFill(['type' => 'removed_module'])->saveQuietly();

        $this->assertFalse($this->service->deliver()->success);

        $this->assertSame('No server type removed_module found for service '.$this->service->id, $this->service->fresh()->delivery_errors);
    }
}
