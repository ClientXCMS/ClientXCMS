<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use Database\Seeders\GatewaySeeder;
use Database\Seeders\ServerSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Paying from the billing-cycle form creates and pays a renewal. It must follow the renew rules
 * (Service::canRenew), otherwise a customer could revive an expired or cancelled service.
 */
class ServiceBillingRenewalGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ServerSeeder::class);
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
    }

    public function test_expired_service_cannot_be_renewed_through_the_billing_route(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'expired', ['monthly' => 10, 'quarterly' => 30]);
        $service->billing = 'monthly';
        $service->status = Service::STATUS_EXPIRED;
        $service->expires_at = now()->subDay();
        $service->saveQuietly();
        $this->assertFalse($service->refresh()->canRenew());

        $this->actingAs($customer, 'web')
            ->post(route('front.services.billing', ['service' => $service->uuid]), [
                'billing' => 'quarterly',
                'gateway' => 'balance',
                'pay' => 'on',
            ])
            ->assertRedirect(route('front.services.show', ['service' => $service->uuid]))
            ->assertSessionHas('error');

        $service->refresh();
        $this->assertNull($service->invoice_id);
        $this->assertSame('monthly', $service->billing);
        $this->assertSame(0, Invoice::where('customer_id', $customer->id)->count());
        $this->assertDatabaseMissing('service_renewals', ['service_id' => $service->id]);
    }

    public function test_active_service_can_still_change_cycle_and_pay_the_renewal(): void
    {
        Setting::updateSettings(['store_currency' => 'USD']);
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'active', ['monthly' => 10, 'quarterly' => 30]);
        $service->billing = 'monthly';
        $service->expires_at = now()->addDays(2);
        $service->saveQuietly();
        $this->assertTrue($service->refresh()->canRenew());

        $this->actingAs($customer, 'web')
            ->post(route('front.services.billing', ['service' => $service->uuid]), [
                'billing' => 'quarterly',
                'gateway' => 'balance',
                'pay' => 'on',
            ])
            ->assertRedirect();

        $service->refresh();
        $this->assertSame('quarterly', $service->billing);
        $this->assertNotNull($service->invoice_id);
        $this->assertDatabaseHas('service_renewals', ['service_id' => $service->id, 'invoice_id' => $service->invoice_id]);
    }
}
