<?php

namespace Tests\Feature\Security;

use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A customer must not be able to switch a recurring service to a one-time (or free) cycle from the client
 * area: that wiped the expiry date and made the service permanent without paying the one-time price.
 */
class ServiceBillingChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_cannot_switch_recurring_service_to_onetime(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'active', ['monthly' => 10, 'onetime' => 100]);
        $service->billing = 'monthly';
        $service->expires_at = now()->addDays(2);
        $service->saveQuietly();

        $this->actingAs($customer, 'web')
            ->post(route('front.services.billing', ['service' => $service->uuid]), ['billing' => 'onetime'])
            ->assertSessionHasErrors(['billing']);

        $service->refresh();
        $this->assertSame('monthly', $service->billing);
        $this->assertNotNull($service->expires_at);
        $this->assertSame(0, Invoice::where('customer_id', $customer->id)->count());
    }

    public function test_customer_cannot_change_billing_of_a_onetime_service(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'active', ['monthly' => 10, 'onetime' => 100]);
        $service->billing = 'onetime';
        $service->expires_at = null;
        $service->saveQuietly();

        $this->actingAs($customer, 'web')
            ->post(route('front.services.billing', ['service' => $service->uuid]), ['billing' => 'monthly'])
            ->assertForbidden();

        $this->assertSame('onetime', $service->refresh()->billing);
    }

    public function test_customer_can_still_switch_between_recurring_cycles(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'active', ['monthly' => 10, 'quarterly' => 30, 'onetime' => 100]);
        $service->billing = 'monthly';
        $expiresAt = now()->addDays(2)->startOfSecond();
        $service->expires_at = $expiresAt;
        $service->saveQuietly();

        $this->actingAs($customer, 'web')
            ->post(route('front.services.billing', ['service' => $service->uuid]), ['billing' => 'quarterly'])
            ->assertRedirect(route('front.services.show', ['service' => $service->uuid]))
            ->assertSessionHas('success');

        $service->refresh();
        $this->assertSame('quarterly', $service->billing);
        $this->assertEquals($expiresAt, $service->expires_at);
    }
}
