<?php

namespace Tests\Feature\Security;

use App\Models\Account\CustomerAccountAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Domain nameserver / DNS changes require an active service and, for a sub-user, the
 * "service.options" permission ("service.show" alone is view-only).
 */
class DomainManagementAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const ATTACKER_NS = ['ns1.attacker.example', 'ns2.attacker.example'];

    private const ORIGINAL_NS = ['ns1.host.example', 'ns2.host.example'];

    protected function setUp(): void
    {
        putenv('DOMAIN_MANAGEMENT_ENABLED=true'); // feature flag read when routes are registered
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('DOMAIN_MANAGEMENT_ENABLED');
    }

    private function domainService(int $customerId, string $status)
    {
        $service = $this->createServiceModel($customerId, $status, []);
        $service->type = 'domain';
        $service->name = 'victim-shop.com';
        $service->data = ['domain' => 'victim-shop.com', 'tld' => '.com', 'nameservers' => self::ORIGINAL_NS];
        $service->saveQuietly();

        return $service;
    }

    private function subUser(int $ownerId, array $permissions)
    {
        $sub = $this->createCustomerModel();
        CustomerAccountAccess::create([
            'owner_customer_id' => $ownerId,
            'sub_customer_id' => $sub->id,
            'created_by_customer_id' => $ownerId,
            'permissions' => $permissions,
            'all_services' => true,
        ]);

        return $sub;
    }

    public function test_owner_of_a_suspended_domain_cannot_change_nameservers_or_dns(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->domainService($customer->id, 'suspended');

        $this->actingAs($customer, 'web')
            ->post(route('front.services.domains.nameservers', ['service' => $service->uuid]), ['nameservers' => self::ATTACKER_NS])
            ->assertForbidden();
        $this->actingAs($customer, 'web')
            ->post(route('front.services.domains.dns.store', ['service' => $service->uuid]), ['type' => 'A', 'name' => '@', 'value' => '203.0.113.66', 'ttl' => 300])
            ->assertForbidden();

        $data = $service->fresh()->data;
        $this->assertSame(self::ORIGINAL_NS, $data['nameservers']);
        $this->assertEmpty($data['dns_records'] ?? []);
    }

    public function test_view_only_sub_user_cannot_change_nameservers(): void
    {
        $owner = $this->createCustomerModel();
        $service = $this->domainService($owner->id, 'active');
        $readOnly = $this->subUser($owner->id, ['service.show']);

        $this->actingAs($readOnly, 'web')
            ->post(route('front.services.domains.nameservers', ['service' => $service->uuid]), ['nameservers' => self::ATTACKER_NS])
            ->assertForbidden();

        $this->assertSame(self::ORIGINAL_NS, $service->fresh()->data['nameservers']);
    }

    public function test_owner_of_an_active_domain_can_change_nameservers_and_dns(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->domainService($customer->id, 'active');

        $this->actingAs($customer, 'web')
            ->post(route('front.services.domains.nameservers', ['service' => $service->uuid]), ['nameservers' => self::ATTACKER_NS])
            ->assertSessionHas('success');
        $this->actingAs($customer, 'web')
            ->post(route('front.services.domains.dns.store', ['service' => $service->uuid]), ['type' => 'A', 'name' => '@', 'value' => '203.0.113.66', 'ttl' => 300])
            ->assertSessionHas('success');

        $data = $service->fresh()->data;
        $this->assertSame(self::ATTACKER_NS, $data['nameservers']);
        $this->assertSame('203.0.113.66', $data['dns_records'][0]['value']);
    }

    public function test_sub_user_with_options_permission_can_change_nameservers(): void
    {
        $owner = $this->createCustomerModel();
        $service = $this->domainService($owner->id, 'active');
        $manager = $this->subUser($owner->id, ['service.show', 'service.options']);

        $this->actingAs($manager, 'web')
            ->post(route('front.services.domains.nameservers', ['service' => $service->uuid]), ['nameservers' => self::ATTACKER_NS])
            ->assertSessionHas('success');

        $this->assertSame(self::ATTACKER_NS, $service->fresh()->data['nameservers']);
    }
}
