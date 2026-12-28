<?php

namespace Tests\Feature\Admin;

use App\Models\Admin\Permission;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerReactivationTest extends TestCase
{
    use RefreshDatabase;

    public static function blocks(): array
    {
        return [['suspend'], ['ban']];
    }

    public static function otherSuspensionReasons(): array
    {
        return [['Abuse report'], [Service::SUSPEND_REASON_EXPIRED]];
    }

    private function reactivate(int $customerId): void
    {
        $this->performAdminAction('POST', route('admin.customers.action', ['customer' => $customerId, 'action' => 'reactivate']), [], [Permission::MANAGE_CUSTOMERS])
            ->assertSessionHas('success');
    }

    #[DataProvider('blocks')]
    public function test_reactivation_lifts_the_suspensions_caused_by_the_customer_block(string $block): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $customer->{$block}('Unpaid', true, false);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);

        $this->reactivate($customer->id);

        $this->assertFalse($customer->fresh()->isBlocked());
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_reactivation_lifts_a_suspension_stored_without_a_reason_by_an_older_version(): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $customer->suspend('Unpaid', true, false);
        $service->refresh()->update(['suspend_reason' => null]);

        $this->reactivate($customer->id);

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    #[DataProvider('blocks')]
    public function test_reactivation_keeps_a_service_whose_cancellation_took_effect_suspended(string $block): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $service->update(['expires_at' => now()->addDays(3)]);
        $customer->{$block}('Unpaid', true, false);
        $this->assertTrue($service->fresh()->cancel('No longer needed', now()->toDateTime(), true)->success);
        $this->artisan('services:expire');
        $this->travelTo(now()->addDays(4));
        $this->artisan('services:expire');
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);

        $this->reactivate($customer->id);

        $this->assertFalse($customer->fresh()->isBlocked());
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        $this->assertNotNull($service->fresh()->cancelled_at);
    }

    #[DataProvider('otherSuspensionReasons')]
    public function test_reactivation_keeps_the_suspensions_decided_for_another_reason(string $reason): void
    {
        Notification::fake();
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id);
        $this->assertTrue($service->suspend($reason, false)->success);
        $customer->suspend('Unpaid', true, false);

        $this->reactivate($customer->id);

        $this->assertFalse($customer->fresh()->isBlocked());
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        $this->assertSame($reason, $service->fresh()->suspend_reason);
    }
}
