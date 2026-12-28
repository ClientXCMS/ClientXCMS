<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ServiceCustomerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_service_keeps_its_customer_when_its_details_are_edited(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $other = \App\Models\Account\Customer::factory()->create();

        $this->update($service, $other->id)->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id' => __('provisioning.admin.services.show.customer_locked')]);
        $this->assertSame('Test Service', $service->fresh()->name);
        $this->assertSame($service->customer_id, $service->fresh()->customer_id);

        $this->update($service, (string) $service->customer_id)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Renamed', $service->fresh()->name);
    }

    private function update(Service $service, int|string $customer): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.services.update', $service), [
            'name' => 'Renamed', 'customer_id' => $customer, 'type' => 'none', 'status' => 'active', 'currency' => 'USD', 'billing' => 'monthly',
            'product_id' => 'none', 'server_id' => 'none', 'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ]);
    }
}
