<?php

namespace Tests\Feature\Api\Application\Provisioning;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\Admin\Admin;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceStateApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function callAction(Service $service, string $action, array $data = []): TestResponse
    {
        $token = Admin::factory()->create()->createToken('integration', ["services:{$action}"])->plainTextToken;

        return $this->withToken($token)->postJson("/api/application/services/{$service->id}/{$action}", $data);
    }

    private function service(string $status): Service
    {
        return $this->createServiceModel($this->createCustomerModel()->id, $status);
    }

    private function row(Service $service): object
    {
        return DB::table('services')->where('id', $service->id)->first();
    }

    private function refuseChanges(): void
    {
        $driver = new class extends RecordingServerType
        {
            public function suspendAccount(Service $service): ServiceStateChangeDTO
            {
                return new ServiceStateChangeDTO($service, false, 'Panel is unreachable');
            }

            public function unsuspendAccount(Service $service): ServiceStateChangeDTO
            {
                return new ServiceStateChangeDTO($service, false, 'Panel is unreachable');
            }

            public function expireAccount(Service $service): ServiceStateChangeDTO
            {
                throw new \Exception('Panel is unreachable');
            }
        };
        app('extension')->addProductType(new RecordingProductType($driver));
    }

    public function test_suspend_suspends_the_service_with_its_reason(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->callAction($service, 'suspend', ['reason' => 'unpaid'])
            ->assertOk()
            ->assertJsonPath('data.id', $service->id)
            ->assertJsonPath('result.0.success', true)
            ->assertJsonPath('result.1', 'suspended');

        $row = $this->row($service);
        $this->assertSame(Service::STATUS_SUSPENDED, $row->status);
        $this->assertNotNull($row->suspended_at);
        $this->assertSame('unpaid', $row->suspend_reason);
    }

    #[DataProvider('notifyValues')]
    public function test_the_customer_is_told_of_the_suspension_only_when_asked(array $data, int $sent): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->callAction($service, 'suspend', $data)->assertOk();

        Notification::assertSentTimes(ServiceSuspendedEmail::class, $sent);
    }

    public static function notifyValues(): array
    {
        return [
            'asked' => [['notify' => true], 1],
            'declined' => [['notify' => false], 0],
            'not given' => [[], 0],
        ];
    }

    public function test_an_invalid_reason_is_refused(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->callAction($service, 'suspend', ['reason' => ['unpaid']])->assertUnprocessable()->assertInvalid('reason');
        $this->callAction($service, 'suspend', ['reason' => str_repeat('a', 256)])->assertUnprocessable()->assertInvalid('reason');

        $this->assertSame(Service::STATUS_ACTIVE, $this->row($service)->status);
    }

    public function test_expire_ends_the_service(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->callAction($service, 'expire')
            ->assertOk()
            ->assertJsonPath('data.id', $service->id)
            ->assertJsonPath('result.0.success', true)
            ->assertJsonPath('result.1', 'expired');

        $row = $this->row($service);
        $this->assertSame(Service::STATUS_EXPIRED, $row->status);
        $this->assertLessThanOrEqual(now()->toDateTimeString(), $row->expires_at);
    }

    public function test_unsuspend_reactivates_the_service(): void
    {
        $service = $this->service(Service::STATUS_SUSPENDED);

        $this->callAction($service, 'unsuspend')->assertOk()->assertJsonPath('result.success', true);

        $this->assertSame(Service::STATUS_ACTIVE, $this->row($service)->status);
    }

    #[DataProvider('refusals')]
    public function test_a_change_the_server_refuses_answers_an_error(string $action, array $data, string $before, string $after): void
    {
        $this->refuseChanges();
        $service = $this->service($before);
        $service->update(['type' => RecordingServerType::UUID]);

        $this->callAction($service, $action, $data)
            ->assertUnprocessable()
            ->assertJsonPath('error', 'Panel is unreachable')
            ->assertJsonPath('data.status', $after);

        $this->assertSame($after, $this->row($service)->status);
    }

    public static function refusals(): array
    {
        return [
            'suspend' => ['suspend', [], Service::STATUS_ACTIVE, Service::STATUS_ACTIVE],
            'unsuspend' => ['unsuspend', [], Service::STATUS_SUSPENDED, Service::STATUS_SUSPENDED],
            'expire without force' => ['expire', ['force' => false], Service::STATUS_ACTIVE, Service::STATUS_ACTIVE],
            'expire' => ['expire', [], Service::STATUS_ACTIVE, Service::STATUS_EXPIRED],
        ];
    }
}
