<?php

namespace Tests\Feature\Services;

use App\Events\Core\Service\ServiceDeliveryFailed;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Fixtures\RefusingDeliveryServerType;
use Tests\TestCase;

class FailedDeliveryReasonTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = RefusingDeliveryServerType::REASON;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        app('extension')->addProductType(new RecordingProductType(new RefusingDeliveryServerType));
        $this->service = $this->createServiceModel($this->createCustomerModel()->id);
        $this->service->forceFill(['type' => RecordingServerType::UUID, 'status' => Service::STATUS_PENDING])->saveQuietly();
    }

    public function test_the_result_of_a_failed_delivery_has_the_reason_kept_on_the_service(): void
    {
        Event::fake([ServiceDeliveryFailed::class]);

        $result = $this->service->fresh()->deliver();

        $this->assertFalse($result->success);
        $this->assertSame(self::REASON, $result->message);
        $this->assertSame(self::REASON, $this->service->fresh()->delivery_errors);
        $this->assertSame(Service::STATUS_PENDING, $this->service->fresh()->status);
        Event::assertDispatchedTimes(ServiceDeliveryFailed::class, 1);
    }

    public function test_the_staff_reads_the_reason_from_the_button_and_from_the_mass_action(): void
    {
        $this->performAdminAction('POST', route('admin.services.delivery', ['service' => $this->service]))->assertSessionHas('error', self::REASON);

        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'deliver', 'ids' => (string) $this->service->id]);
        $this->assertStringContainsString(__('admin.flash.mass_action_failed', ['id' => $this->service->id, 'message' => self::REASON]), session('error'));
    }

    public function test_the_customer_does_not_read_the_reason(): void
    {
        $this->service->fresh()->deliver();
        $this->actingAs($this->service->customer, 'web');

        $this->get(route('front.services.index'))->assertOk()->assertDontSee(self::REASON);
        $this->get(route('front.services.show', ['service' => $this->service->uuid]))->assertOk()->assertDontSee(self::REASON);
    }
}
