<?php

namespace Tests\Feature\Console;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Mail\Service\NotifyExpirationEmail;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\ScriptedGatewayType;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServiceTaskIsolationTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Exceptions::fake();
        Mail::fake();
        $this->customer = $this->createCustomerModel();
    }

    public function test_the_expiration_task_goes_on_after_a_service_whose_module_breaks(): void
    {
        app('extension')->addProductType(new RecordingProductType(new class extends RecordingServerType
        {
            public function expireAccount(Service $service): ServiceStateChangeDTO
            {
                throw new \TypeError('Module broken');
            }

            public function suspendAccount(Service $service): ServiceStateChangeDTO
            {
                throw new \TypeError('Module broken');
            }
        }));
        $states = [
            Service::STATUS_EXPIRED => ['status' => Service::STATUS_SUSPENDED, 'expires_at' => now()->subDays(30)],
            Service::STATUS_SUSPENDED => ['status' => Service::STATUS_ACTIVE, 'expires_at' => now()->subHour()],
            Service::STATUS_CANCELLED => ['status' => Service::STATUS_ACTIVE, 'expires_at' => now()->addMonth(), 'cancelled_at' => now()->subHour(), 'cancelled_reason' => 'Asked', 'is_cancelled' => false],
            Service::STATUS_HIDDEN => ['status' => Service::STATUS_EXPIRED, 'expires_at' => now()->subDays(200)],
        ];
        $services = [];
        foreach ($states as $expected => $state) {
            $this->service(['type' => RecordingServerType::UUID] + $state);
            $services[$expected] = $this->service($state);
        }

        $this->artisan('services:expire')->assertExitCode(Command::FAILURE);

        foreach ($services as $expected => $service) {
            $this->assertSame($expected, $service->fresh()->status);
        }
        Exceptions::assertReported(fn (\TypeError $e) => $e->getMessage() === 'Module broken');
        Exceptions::assertReportedCount(3);
    }

    public function test_the_expiration_notices_and_the_collection_go_on_after_an_error(): void
    {
        Setting::updateSettings(['notifications_expiration_days' => '3'], null, false);
        app(PaymentTypeService::class)->add(ScriptedGatewayType::UUID, ScriptedGatewayType::class);
        $this->createGateway(ScriptedGatewayType::UUID);
        GatewayService::forgotAvailable();
        ScriptedGatewayType::$charges = [];
        ScriptedGatewayType::$answer = 'paid';
        ScriptedGatewayType::$onCharge = fn () => count(ScriptedGatewayType::$charges) === 1 ? throw new \TypeError('Gateway broken') : null;
        [$first, $second] = [$this->subscribed(), $this->subscribed()];
        $notices = 0;
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$notices) {
            if ($event->notification instanceof NotifyExpirationEmail && ++$notices === 1) {
                throw new \TypeError('Mail broken');
            }
        });

        $this->artisan('services:notify-expiration')->assertExitCode(Command::FAILURE);

        $this->assertSame(2, $notices);
        $this->assertSame([Invoice::STATUS_PENDING, Invoice::STATUS_PAID], [$first->fresh()->status, $second->fresh()->status]);
        Exceptions::assertReportedCount(2);
        $this->assertStringContainsString('Gateway broken', $first->customer->services()->oldest('id')->first()->getMetadata('renewal_error'));
    }

    private function service(array $state): Service
    {
        $service = $this->createServiceModel($this->customer->id);
        $service->forceFill($state)->saveQuietly();

        return $service;
    }

    private function subscribed(): Invoice
    {
        $invoice = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'USD']);
        $service = $this->service(['billing' => 'monthly', 'expires_at' => now()->addDays(3), 'invoice_id' => $invoice->id]);
        Subscription::create(['customer_id' => $this->customer->id, 'service_id' => $service->id, 'state' => 'active', 'payment_method_id' => 'scripted_'.$this->customer->id, 'billing_day' => DB::scalar('select day(curdate())')]);

        return $invoice;
    }
}
