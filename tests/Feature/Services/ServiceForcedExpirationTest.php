<?php

namespace Tests\Feature\Services;

use App\Events\Core\Service\ServiceExpired;
use App\Exceptions\ExternalApiException;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceForcedExpirationTest extends TestCase
{
    use RefreshDatabase;

    private RecordingServerType $driver;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($this->driver));
        $this->service = $this->createServiceModel(Customer::factory()->create()->id);
        $this->service->update(['type' => RecordingServerType::UUID]);
        Event::fake([ServiceExpired::class]);
    }

    /** @return array<string, array{bool}> */
    public static function failures(): array
    {
        return ['the server answers a failure' => [false], 'the server call throws' => [true]];
    }

    #[DataProvider('failures')]
    public function test_a_forced_expiration_ends_the_service_and_reports_the_failure(bool $throws): void
    {
        $this->failWith('Account not found', $throws);

        $result = $this->service->expire(true);

        $this->assertFalse($result->success);
        $this->assertSame('Account not found', $result->message);
        $stored = $this->service->fresh();
        $this->assertSame(Service::STATUS_EXPIRED, $stored->status);
        $this->assertSame('Account not found', $stored->delivery_errors);
        $log = ActionLog::where('action', ActionLog::SERVICE_EXPIRED)->where('model_id', $stored->id)->sole();
        $this->assertSame('Account not found', $log->payload['message']);
        Event::assertDispatchedTimes(ServiceExpired::class, 1);
    }

    #[DataProvider('failures')]
    public function test_an_expiration_that_is_not_forced_leaves_the_service_running_on_failure(bool $throws): void
    {
        $this->failWith('Account not found', $throws);

        $this->assertFalse($this->service->expire()->success);

        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
        $this->assertSame($throws ? 'Account not found' : null, $this->service->fresh()->delivery_errors);
        Event::assertNotDispatched(ServiceExpired::class);
    }

    private function failWith(string $message, bool $throws): void
    {
        $this->driver->expireFailure = $throws ? new ExternalApiException($message) : null;
        $this->driver->expireRefusal = $throws ? null : $message;
    }
}
