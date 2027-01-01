<?php

namespace Tests\Feature\Services;

use App\Abstracts\AbstractServerType;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Events\Core\Service\ServiceDelivered;
use App\Events\Core\Service\ServiceDeliveryFailed;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

/** A service waiting for its delivery is created once on its server, whoever delivers it. */
class ServiceDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private AbstractServerType $server;

    private Service $service;

    private InvoiceItem $line;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Event::fake([ServiceDelivered::class, ServiceDeliveryFailed::class]);
        $this->server = new class extends AbstractServerType
        {
            protected string $uuid = RecordingServerType::UUID;

            /** @var list<int> open transactions at each call */
            public array $calls = [];

            /** Called once, while the server creates the account. */
            public ?\Closure $meanwhile = null;

            public string|\Throwable|null $refusal = null;

            public function findServer(Product $product): ?Server
            {
                return null;
            }

            public function createAccount(Service $service): ServiceStateChangeDTO
            {
                $this->calls[] = DB::transactionLevel();
                [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                $meanwhile?->__invoke();
                if ($this->refusal instanceof \Throwable) {
                    throw $this->refusal;
                }

                return new ServiceStateChangeDTO($service, $this->refusal === null, $this->refusal ?? 'Created');
            }
        };
        app('extension')->addProductType(new RecordingProductType($this->server));
        $product = $this->createProductModel('active', 10);
        $product->update(['type' => RecordingServerType::UUID]);
        $this->service = $this->createServiceModel($this->createCustomerModel()->id, Service::STATUS_PENDING);
        $this->service->forceFill(['type' => RecordingServerType::UUID, 'product_id' => $product->id])->save();
        $invoice = Invoice::factory()->create(['customer_id' => $this->service->customer_id, 'status' => Invoice::STATUS_PAID, 'paid_at' => now(), 'currency' => 'USD']);
        $this->line = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'service', 'related_id' => $product->id, 'quantity' => 1, 'data' => ['billing' => 'monthly']]);
        $this->line->attachMetadata('services', $this->service->id);
    }

    public function test_a_service_delivered_several_times_at_once_is_created_once_on_its_server(): void
    {
        [$first, $during, $after] = [$this->service->fresh(), $this->service->fresh(), $this->service->fresh()];
        $transactions = DB::transactionLevel();
        $waiting = null;
        $this->server->meanwhile = function () use ($during, &$waiting) {
            $waiting = $during->deliver();
        };

        $this->assertTrue($first->deliver()->success);

        $this->assertFalse($waiting->success);
        $this->assertSame(__('provisioning.admin.services.renewals.refused.in_progress'), $waiting->message);
        $this->assertTrue($after->deliver()->success, 'the service is in use');
        $this->assertSame(Service::STATUS_ACTIVE, $after->status);
        $this->assertDeliveredOnce();
        $this->assertSame([$transactions], $this->server->calls, 'nothing is held in the database while the server answers');
    }

    public function test_another_service_is_delivered_without_waiting(): void
    {
        $other = $this->service->replicate()->fill(['uuid' => 'other-service']);
        $other->save();
        $this->server->meanwhile = fn () => $this->assertTrue($other->fresh()->deliver()->success);

        $this->assertTrue($this->service->fresh()->deliver()->success);

        $this->assertSame([Service::STATUS_ACTIVE, Service::STATUS_ACTIVE], Service::pluck('status')->all());
        $this->assertCount(2, $this->server->calls);
    }

    public function test_a_paid_line_met_during_its_delivery_is_taken_again_by_the_next_run(): void
    {
        $answer = null;
        $this->server->meanwhile = function () use (&$answer) {
            $answer = rescue(fn () => $this->line->fresh()->tryDeliver(), fn (\Throwable $e) => $e->getMessage(), false);
        };

        $this->assertTrue($this->service->fresh()->deliver()->success);

        $this->assertStringContainsString(__('provisioning.admin.services.renewals.refused.in_progress'), $answer);
        $this->assertNull($this->line->fresh()->delivered_at);

        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertNotNull($this->line->fresh()->delivered_at);
        $this->assertDeliveredOnce();
    }

    public function test_a_delivery_refused_by_the_server_is_tried_again(): void
    {
        foreach (['Server full', new \RuntimeException('Server down'), new \TypeError('server type error')] as $refusal) {
            $this->server->refusal = $refusal;
            rescue(fn () => $this->assertFalse($this->service->fresh()->deliver()->success), report: false);
        }
        $this->assertCount(3, $this->server->calls);
        $this->server->refusal = null;

        $this->assertTrue($this->service->fresh()->deliver()->success);

        $this->assertCount(4, $this->server->calls);
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
    }

    public function test_a_service_whose_delivery_was_just_refused_is_not_sent_again_by_a_request_opened_before(): void
    {
        $opened = $this->service->fresh();
        $this->server->refusal = 'Server full';
        $this->assertFalse($this->service->fresh()->deliver()->success);

        $this->assertFalse($opened->deliver()->success);

        $this->assertCount(1, $this->server->calls);
        $this->assertSame([1, 'Server full'], [(int) $opened->delivery_attempts, $opened->delivery_errors]);
    }

    private function assertDeliveredOnce(): void
    {
        $this->assertCount(1, $this->server->calls);
        $stored = $this->service->fresh();
        $this->assertSame([Service::STATUS_ACTIVE, 1, null], [$stored->status, (int) $stored->delivery_attempts, $stored->delivery_errors]);
        $this->assertSame(9, (int) $stored->product->stock);
        Event::assertDispatchedTimes(ServiceDelivered::class, 1);
        Event::assertNotDispatched(ServiceDeliveryFailed::class);
    }
}
