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

class ServiceBillingRenewalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ServerSeeder::class);
        $this->seed(StoreSeeder::class);
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['store_currency' => 'USD']);
    }

    public function test_paying_from_the_billing_form_follows_the_renewal_rules(): void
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
            ->assertSessionHas('error', __('client.alerts.cannot_renew'));

        $service->refresh();
        $this->assertNull($service->invoice_id);
        $this->assertSame('monthly', $service->billing);
        $this->assertSame(0, Invoice::where('customer_id', $customer->id)->count());
        $this->assertDatabaseMissing('service_renewals', ['service_id' => $service->id]);
    }

    public function test_active_service_can_still_change_cycle_and_pay_the_renewal(): void
    {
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

    public function test_the_billing_cycle_can_be_saved_without_paying_once_the_renewals_are_used_up(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'active', ['monthly' => 10, 'quarterly' => 30]);
        $service->update(['billing' => 'monthly', 'max_renewals' => 1, 'renewals' => 1]);
        $url = route('front.services.billing', ['service' => $service->uuid]);

        $this->actingAs($customer, 'web')->post($url, ['billing' => 'quarterly', 'gateway' => 'balance', 'pay' => ''])->assertSessionHas('error');
        $this->assertSame('monthly', $service->fresh()->billing);

        $this->actingAs($customer, 'web')->post($url, ['billing' => 'quarterly'])->assertSessionHas('success');
        $this->assertSame('quarterly', $service->fresh()->billing);
        $this->assertSame(0, Invoice::where('customer_id', $customer->id)->count());
    }
}
