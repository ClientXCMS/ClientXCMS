<?php

namespace Tests\Feature\Api\Application\Provisioning;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_api_answers_not_found_at_the_address_of_a_service_that_no_longer_exists(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, 'suspended');
        $address = '/api/application/services/'.substr($service->id.'abcdefab', 0, 8).'-1234-4abc-8def-1234567890ab';

        $this->performAction('POST', $address.'/unsuspend', ['services:unsuspend', 'services:delete'])->assertNotFound();
        $this->performAction('DELETE', $address, ['services:unsuspend', 'services:delete'])->assertNotFound();

        $this->assertNotSoftDeleted($service);
        $this->assertSame('suspended', $service->fresh()->status);
    }

    public function test_the_api_finds_a_service_by_its_uuid_and_by_its_number(): void
    {
        foreach (['uuid', 'id'] as $key) {
            $service = $this->createServiceModel($this->createCustomerModel()->id, 'suspended');
            $address = '/api/application/services/'.$service->$key;

            $this->performAction('POST', $address.'/unsuspend', ['services:unsuspend', 'services:delete'])->assertOk()->assertJsonPath('data.id', $service->id);
            $this->assertSame('active', $service->fresh()->status);

            $this->performAction('DELETE', $address, ['services:unsuspend', 'services:delete'])->assertOk()->assertJsonPath('id', $service->id);
            $this->assertSoftDeleted($service);
        }
    }
}
