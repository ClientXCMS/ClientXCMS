<?php

namespace Tests\Feature\Admin\Provisioning;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Events\Core\Service\ServiceExpired;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceRedeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function service(string $status, int $attempts): Service
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, $status);
        DB::table('services')->where('id', $service->id)->update(['delivery_attempts' => $attempts, 'expires_at' => '2036-03-20 10:00:00']);

        return $service->fresh();
    }

    #[DataProvider('states')]
    public function test_redelivery_is_offered_only_when_it_can_succeed(string $status, int $attempts, bool $offered): void
    {
        $service = $this->service($status, $attempts);

        $response = $this->performAdminAction('GET', route('admin.services.show', $service), [], ['admin.show_services', 'admin.deliver_services'])->assertOk();

        $this->assertSame($offered, str_contains($response->getContent(), 'action="'.route('admin.services.reinstall', $service).'"'));
    }

    public static function states(): array
    {
        return [
            'waiting after a failed delivery' => [Service::STATUS_PENDING, 1, true],
            'waiting for its first delivery' => [Service::STATUS_PENDING, 0, false],
            'active' => [Service::STATUS_ACTIVE, 1, false],
            'suspended' => [Service::STATUS_SUSPENDED, 1, false],
            'expired' => [Service::STATUS_EXPIRED, 1, false],
        ];
    }

    public function test_redelivery_clears_the_failed_attempt_and_keeps_the_end_date(): void
    {
        Event::fake([ServiceExpired::class]);
        $driver = $this->driver(true);
        $service = $this->service(Service::STATUS_PENDING, 1);
        $service->update(['type' => RecordingServerType::UUID]);

        $this->performAdminAction('POST', route('admin.services.reinstall', $service), [], ['admin.deliver_services'])
            ->assertSessionHas('info', __('provisioning.admin.services.delivery.reinstall'))
            ->assertSessionMissing('error');

        $row = DB::table('services')->where('id', $service->id)->first();
        $this->assertSame(1, $driver->removed);
        $this->assertSame(Service::STATUS_PENDING, $row->status);
        $this->assertSame('2036-03-20 10:00:00', $row->expires_at);
        Event::assertNotDispatched(ServiceExpired::class);
    }

    public function test_redelivery_tells_when_the_failed_attempt_could_not_be_cleared(): void
    {
        $this->driver(false);
        $service = $this->service(Service::STATUS_PENDING, 1);
        $service->update(['type' => RecordingServerType::UUID]);

        $this->performAdminAction('POST', route('admin.services.reinstall', $service), [], ['admin.deliver_services'])
            ->assertSessionHas('error', 'nothing to remove');

        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
    }

    public function test_redelivery_needs_the_delivery_permission(): void
    {
        $driver = $this->driver(true);
        $service = $this->service(Service::STATUS_PENDING, 1);
        $service->update(['type' => RecordingServerType::UUID]);

        $this->performAdminAction('POST', route('admin.services.reinstall', $service), [], ['admin.manage_services'])->assertForbidden();

        $this->assertSame(0, $driver->removed);
    }

    private function driver(bool $success): RecordingServerType
    {
        $driver = new class($success) extends RecordingServerType
        {
            public int $removed = 0;

            public function __construct(private bool $success) {}

            public function expireAccount(Service $service): ServiceStateChangeDTO
            {
                $this->removed++;

                return new ServiceStateChangeDTO($service, $this->success, $this->success ? 'removed' : 'nothing to remove');
            }
        };
        app('extension')->addProductType(new RecordingProductType($driver));

        return $driver;
    }
}
