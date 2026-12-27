<?php

namespace Tests\Feature\Console;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Events\Core\Service\ServiceDeliveryFailed;
use App\Events\Core\Service\ServiceUnsuspended;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

/** A module may answer "not done" to a suspension, an unsuspension or an end, instead of raising an exception. */
class RefusedServiceActionTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'The panel answered 502';

    private RecordingServerType $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Event::fake([ServiceDeliveryFailed::class, ServiceUnsuspended::class]);
        $this->driver = new class extends RecordingServerType
        {
            /** @var array{success: bool, data?: array}|\Throwable */
            public array|\Throwable $answer = ['success' => false];

            public array $calls = [];

            public bool $announces = false;

            public function suspendAccount(Service $service): ServiceStateChangeDTO
            {
                return $this->answer('suspend', $service);
            }

            public function unsuspendAccount(Service $service): ServiceStateChangeDTO
            {
                return $this->answer('unsuspend', $service);
            }

            public function expireAccount(Service $service): ServiceStateChangeDTO
            {
                return $this->answer('expire', $service);
            }

            private function answer(string $action, Service $service): ServiceStateChangeDTO
            {
                $this->calls[] = $action;
                if ($this->announces) {
                    $service->delivery_errors = 'The panel answered 502';
                    event(new ServiceDeliveryFailed($service, new ServiceStateChangeDTO($service, false, 'The panel answered 502')));
                }
                if ($this->answer instanceof \Throwable) {
                    throw $this->answer;
                }

                return new ServiceStateChangeDTO($service, $this->answer['success'], 'The panel answered 502', $this->answer['data'] ?? []);
            }
        };
        app('extension')->addProductType(new RecordingProductType($this->driver));
    }

    public static function failures(): array
    {
        return [
            'refusal' => [['success' => false]],
            'exception' => [new \RuntimeException(self::REASON)],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_service_paid_late_is_opened_as_soon_as_the_module_accepts(array|\Throwable $failure): void
    {
        $service = $this->lateService();
        $this->driver->answer = $failure;

        $service->renew('monthly');

        $service = $service->fresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertTrue($service->expires_at->isFuture());
        $this->assertSame(self::REASON, $service->delivery_errors);
        $this->performAdminAction('GET', route('admin.services.show', $service))->assertOk()->assertSee(self::REASON);
        $this->artisan('services:unsuspend-paid')->assertExitCode(0);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 1);

        $this->travel(25)->hours();
        $this->artisan('services:unsuspend-paid');
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 2);

        $this->driver->answer = ['success' => true];
        $this->artisan('services:unsuspend-paid');
        $service = $service->fresh();
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
        $this->assertNull($service->suspended_at);
        $this->assertNull($service->delivery_errors);
        $this->assertSame(1, (int) $service->renewals, 'the renewal itself is applied once');
        $this->assertFalse($service->hasMetadata(Service::UNSUSPENSION_DUE));

        $calls = count($this->driver->calls);
        $this->artisan('services:unsuspend-paid');
        $this->assertCount($calls, $this->driver->calls, 'an opened service is left alone');
    }

    public static function changesAfterThePayment(): array
    {
        return [
            'suspended by staff' => [['suspend_reason' => 'Abuse']],
            'due again' => [['expires_at' => '2020-01-01 00:00:00']],
            'ended' => [['status' => 'expired']],
        ];
    }

    #[DataProvider('changesAfterThePayment')]
    public function test_a_service_that_must_stay_closed_is_not_opened(array $change): void
    {
        $service = $this->lateService();
        $service->renew('monthly');
        $this->assertTrue($service->fresh()->hasMetadata(Service::UNSUSPENSION_DUE));
        $this->driver->answer = ['success' => true];
        Service::whereKey($service->id)->update($change);

        $this->artisan('services:unsuspend-paid');

        $this->assertSame($change['status'] ?? Service::STATUS_SUSPENDED, $service->fresh()->status);
        $this->assertFalse($service->fresh()->hasMetadata(Service::UNSUSPENSION_DUE));
    }

    public function test_a_later_suspension_without_a_reason_is_not_undone(): void
    {
        $service = $this->lateService();
        $service->renew('monthly');
        $this->driver->answer = ['success' => true];
        $this->assertTrue($service->fresh()->suspend(null, false)->success);

        $this->artisan('services:unsuspend-paid');

        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
    }

    public function test_the_service_of_a_blocked_customer_waits_until_the_customer_is_unblocked(): void
    {
        $service = $this->lateService();
        $service->renew('monthly');
        $this->driver->answer = ['success' => true];
        $service->customer->attachMetadata('banned', 'true');

        $this->artisan('services:unsuspend-paid');
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);

        $service->customer->detachMetadata('banned');
        $this->artisan('services:unsuspend-paid');
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_a_service_opened_in_part_is_active_and_the_rest_is_tried_again(): void
    {
        $service = $this->lateService();
        $this->driver->answer = ['success' => true, 'data' => ['incomplete' => 'Server 7 : 502']];

        $service->renew('monthly');
        $this->artisan('services:unsuspend-paid');

        $service = $service->fresh();
        $this->assertSame(Service::STATUS_ACTIVE, $service->status);
        $this->assertSame('Server 7 : 502', $service->delivery_errors);
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 1);

        $this->driver->answer = ['success' => true];
        $this->artisan('services:unsuspend-paid');
        $this->assertNull($service->fresh()->delivery_errors);
        $this->assertFalse($service->fresh()->hasMetadata(Service::UNSUSPENSION_DUE));
        Event::assertDispatchedTimes(ServiceUnsuspended::class, 1);
    }

    #[DataProvider('failures')]
    public function test_a_suspension_and_an_end_that_are_not_done_are_announced_once_a_day(array|\Throwable $failure): void
    {
        $unpaid = $this->lateService(Service::STATUS_ACTIVE);
        $this->driver->answer = $failure;

        $this->artisan('services:expire');
        $this->artisan('services:expire');

        $this->assertSame(Service::STATUS_ACTIVE, $unpaid->fresh()->status);
        $this->assertSame(self::REASON, $unpaid->fresh()->delivery_errors);
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 1);

        $this->assertFalse($unpaid->fresh()->expire()->success);
        $this->assertFalse($unpaid->fresh()->expire()->success);
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 2);

        $this->driver->answer = ['success' => true];
        $this->artisan('services:expire');
        $this->assertSame(Service::STATUS_SUSPENDED, $unpaid->fresh()->status);
    }

    public function test_a_reason_already_announced_by_the_module_is_not_announced_twice(): void
    {
        $service = $this->lateService();
        $this->driver->announces = true;

        $this->assertFalse($service->expire()->success);

        $this->assertSame(self::REASON, $service->fresh()->delivery_errors);
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 1);
    }

    #[DataProvider('failures')]
    public function test_a_cancelled_service_that_the_module_does_not_end_is_announced(array|\Throwable $failure): void
    {
        $service = $this->lateService(Service::STATUS_ACTIVE);
        $service->update(['expires_at' => now()->addMonth(), 'cancelled_at' => now()->subHour(), 'cancelled_reason' => 'Too expensive']);
        $this->driver->answer = $failure;

        $this->artisan('services:expire');

        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->assertSame(self::REASON, $service->fresh()->delivery_errors);
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 1);
    }

    private function lateService(string $status = Service::STATUS_SUSPENDED): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, $status);
        $suspended = $status === Service::STATUS_SUSPENDED;
        $service->forceFill([
            'type' => RecordingServerType::UUID,
            'billing' => 'monthly',
            'expires_at' => now()->subHours(12),
            'suspended_at' => $suspended ? now()->subHours(12) : null,
            'suspend_reason' => $suspended ? Service::SUSPEND_REASON_EXPIRED : null,
        ])->saveQuietly();

        return $service->fresh();
    }
}
