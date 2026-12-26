<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class ServiceControllerTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    private function authenticatedCustomer(): array
    {
        $customer = Customer::factory()->create();
        $token = $customer->createToken('client-api', ['*']);

        return [$customer, $token->plainTextToken];
    }

    private function authHeaders(string $token): array
    {
        return [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ];
    }

    public function test_services_created_at_the_same_moment_are_listed_newest_first(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $ids = collect(range(1, 3))->map(fn () => $this->createServiceModel($customer->id)->id);
        Service::query()->toBase()->update(['created_at' => '2026-01-01 00:00:00']);

        $this->withHeaders($this->authHeaders($token))->getJson('/api/client/services')
            ->assertOk()->assertJsonPath('data.*.id', $ids->reverse()->values()->all());
    }

    public function test_customer_can_list_services(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $this->createServiceModel($customer->id, 'active');
        $this->createServiceModel($customer->id, 'suspended');

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'type', 'status', 'status_label', 'expires_at', 'created_at'],
                ],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ])
            ->assertJsonCount(2, 'data');
    }

    public function test_customer_can_filter_services_by_status(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $this->createServiceModel($customer->id, 'active');
        $this->createServiceModel($customer->id, 'suspended');

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services?status=active');

        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_hidden_services_are_not_listed(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $visible = $this->createServiceModel($customer->id, 'active');
        $this->createServiceModel($customer->id, 'hidden');

        $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_hidden_services_are_not_listed_when_filtered_by_hidden_status(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $this->createServiceModel($customer->id, 'hidden');

        $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services?status=hidden')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_customer_cannot_see_other_customer_services(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $otherCustomer = Customer::factory()->create();
        $this->createServiceModel($otherCustomer->id, 'active');

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_customer_can_view_service_details(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $service = $this->createServiceModel($customer->id, 'active');

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services/'.$service->id);

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'name',
                    'type',
                    'status',
                    'status_label',
                    'billing_cycle',
                    'price_ht',
                    'price_ttc',
                    'expires_at',
                    'created_at',
                    'can_renew',
                ],
            ])
            ->assertJson([
                'data' => [
                    'id' => $service->id,
                    'name' => 'Test Service',
                ],
            ]);
    }

    public function test_customer_cannot_view_other_customer_service(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $otherCustomer = Customer::factory()->create();
        $service = $this->createServiceModel($otherCustomer->id, 'active');

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services/'.$service->id);

        $response->assertNotFound();
    }

    public function test_service_details_include_suspension_info_when_suspended(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $service = $this->createServiceModel($customer->id, 'suspended');
        $service->suspend_reason = 'Non-payment';
        $service->suspended_at = now();
        $service->save();

        $response = $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services/'.$service->id);

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'suspension' => ['reason', 'suspended_at'],
                ],
            ]);
    }

    public function test_a_hidden_service_has_no_details_page(): void
    {
        [$customer, $token] = $this->authenticatedCustomer();
        $service = $this->createServiceModel($customer->id, 'hidden');

        $this->withHeaders($this->authHeaders($token))
            ->getJson('/api/client/services/'.$service->id)
            ->assertNotFound()
            ->assertJsonPath('error', __('provisioning.services.not_found'));
    }
}
