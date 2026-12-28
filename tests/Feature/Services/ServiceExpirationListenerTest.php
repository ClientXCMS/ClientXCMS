<?php

namespace Tests\Feature\Services;

use App\Events\Core\Service\ServiceExpired;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceExpirationListenerTest extends TestCase
{
    use RefreshDatabase;

    public static function failures(): array
    {
        return [
            'exception' => [new \RuntimeException('Listener broken'), false],
            'exception, forced' => [new \RuntimeException('Listener broken'), true],
            'error' => [new \TypeError('Listener broken'), false],
            'error, forced' => [new \TypeError('Listener broken'), true],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_service_that_ended_stays_a_success_when_a_listener_fails(\Throwable $failure, bool $force): void
    {
        Exceptions::fake();
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $heard = 0;
        Event::listen(ServiceExpired::class, function () use (&$heard, $failure) {
            $heard++;
            throw $failure;
        });

        $result = $service->expire($force);

        $this->assertTrue($result->success);
        $this->assertSame([Service::STATUS_EXPIRED, null], [$service->fresh()->status, $service->fresh()->delivery_errors]);
        $this->assertSame(1, $heard);
        $this->assertSame(1, ActionLog::where('action', ActionLog::SERVICE_EXPIRED)->where('model_id', $service->id)->count());
        Exceptions::assertReportedCount(1);
    }
}
