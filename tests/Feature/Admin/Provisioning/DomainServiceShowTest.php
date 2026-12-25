<?php

namespace Tests\Feature\Admin\Provisioning;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DomainServiceShowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        putenv('DOMAIN_MANAGEMENT_ENABLED='.(str_ends_with($this->name(), 'managed') ? 'true' : 'false')); // feature flag read when routes are registered
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('DOMAIN_MANAGEMENT_ENABLED');
    }

    public function test_the_page_of_a_domain_offers_its_records_again_while_domains_are_managed(): void
    {
        $this->showDomain()->assertOk()->assertSee(__('provisioning.admin.domain_tlds.tools.retry_dns'));
    }

    public function test_the_page_of_a_domain_opens_once_domain_management_is_off(): void
    {
        $this->showDomain()->assertOk()
            ->assertSee(__('provisioning.admin.domain_tlds.tools.dns_status'))
            ->assertDontSee(__('provisioning.admin.domain_tlds.tools.retry_dns'));
    }

    private function showDomain()
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->forceFill(['type' => 'domain', 'data' => ['domain' => 'example.com', 'apply_default_dns' => true, 'registrar_id' => '1', 'dns_initialization' => ['status' => 'failed']]])->saveQuietly();

        return $this->performAdminAction('GET', route('admin.services.show', $service));
    }
}
