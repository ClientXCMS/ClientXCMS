<?php

namespace Tests\Feature\Front\Store;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainChangeBudgetTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_the_changes_of_a_domain_share_one_budget(): void
    {
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, 'active', []);
        $this->actingAs($customer, 'web');
        $changes = [
            fn () => $this->post(route('front.services.domains.nameservers', $service)),
            fn () => $this->post(route('front.services.domains.dns.store', $service)),
            fn () => $this->delete(route('front.services.domains.dns.destroy', [$service, 'record'])),
        ];

        for ($i = 0; $i < 20; $i++) {
            $this->assertNotSame(429, $changes[$i % 3]()->status());
        }

        foreach ($changes as $change) {
            $change()->assertTooManyRequests();
        }
        $this->actingAs($this->createCustomerModel(), 'web');
        $this->assertNotSame(429, $changes[0]()->status());
    }
}
