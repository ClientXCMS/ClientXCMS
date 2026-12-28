<?php

namespace Tests\Feature\Services;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Events\Core\Service\ServiceDeliveryFailed;
use App\Events\Core\Service\ServiceRenewed;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Fixtures\RefusingDeliveryServerType;
use Tests\TestCase;

class ServerMessageKeptTest extends TestCase
{
    use RefreshDatabase;

    private const GIVEN = 'Quota reached at https://panel.example.com/api?key=x7Kq2';

    private const KEPT = 'Quota reached at https://panel.example.com/api';

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->service->forceFill(['type' => RecordingServerType::UUID, 'status' => Service::STATUS_PENDING, 'billing' => 'monthly'])->saveQuietly();
        $this->service = $this->service->fresh();
    }

    public function test_only_the_answer_of_a_refused_action_is_shortened(): void
    {
        $this->assertSame(self::KEPT, (new ServiceStateChangeDTO($this->service, false, self::GIVEN))->message);
        $this->assertSame(self::GIVEN, (new ServiceStateChangeDTO($this->service, true, self::GIVEN))->message);
    }

    public function test_a_service_keeps_the_reason_of_its_server_whoever_writes_it(): void
    {
        $this->service->update(['delivery_errors' => self::GIVEN]);
        $this->assertSame(self::KEPT, $this->service->fresh()->delivery_errors);

        $this->service->update(['delivery_errors' => null]);
        $this->assertNull($this->service->fresh()->delivery_errors);
    }

    public function test_a_failed_delivery_gives_the_same_reason_everywhere(): void
    {
        Event::fake([ServiceDeliveryFailed::class]);
        app('extension')->addProductType(new RecordingProductType(new RefusingDeliveryServerType(self::GIVEN)));

        $this->performAdminAction('POST', route('admin.services.delivery', ['service' => $this->service]))->assertSessionHas('error', self::KEPT);

        $this->assertSame(self::KEPT, $this->service->fresh()->delivery_errors);
        Event::assertDispatched(ServiceDeliveryFailed::class, fn (ServiceDeliveryFailed $event) => $event->dto->message === self::KEPT);
    }

    public function test_a_refused_renewal_keeps_the_reason_of_its_server(): void
    {
        app('extension')->addProductType(new RecordingProductType(new RecordingServerType));
        $this->service->forceFill(['status' => Service::STATUS_ACTIVE])->saveQuietly();
        // Raised before the server is called: the message does not come from an answer.
        Event::listen(ServiceRenewed::class, fn () => throw new \RuntimeException(self::GIVEN));
        $reasons = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$reasons) {
            $reasons[] = $log->context['reason'] ?? null;
        });

        $this->service->renew();

        $this->assertSame(self::KEPT, $this->service->fresh()->refusedServerRenewal()['message']);
        $this->assertSame(self::KEPT, $this->service->fresh()->delivery_errors);
        $this->assertContains(self::KEPT, $reasons);
    }

    public function test_a_forced_expiration_logs_the_reason_of_the_server(): void
    {
        $driver = new RecordingServerType;
        $driver->expireFailure = new \RuntimeException(self::GIVEN);
        app('extension')->addProductType(new RecordingProductType($driver));

        $this->service->expire(true);

        $log = ActionLog::where('action', ActionLog::SERVICE_EXPIRED)->where('model_id', $this->service->id)->latest('id')->first();
        $this->assertSame(self::KEPT, $log->payload['message']);
        $this->assertSame(self::KEPT, $this->service->fresh()->delivery_errors);
    }
}
