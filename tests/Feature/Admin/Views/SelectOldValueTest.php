<?php

namespace Tests\Feature\Admin\Views;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SelectOldValueTest extends TestCase
{
    use RefreshDatabase;

    private const EDITOR = ['admin.manage_services', 'admin.show_services'];

    private function showWithOldStatus(Service $service, string $status): TestResponse
    {
        return $this->withSession(['_old_input' => ['status' => $status]])
            ->performAdminAction('GET', route('admin.services.show', $service), [], self::EDITOR)
            ->assertOk();
    }

    public function test_a_submitted_value_that_is_not_offered_falls_back_to_the_current_value(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_SUSPENDED);

        $this->showWithOldStatus($service, Service::STATUS_ACTIVE)
            ->assertDontSee('<option value="active"', false)
            ->assertSee('<option value="suspended" selected', false);
    }

    public function test_a_submitted_value_that_is_not_a_single_value_falls_back_to_the_current_value(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_SUSPENDED);

        $this->withSession(['_old_input' => ['status' => [Service::STATUS_PENDING]]])
            ->performAdminAction('GET', route('admin.services.show', $service), [], self::EDITOR)
            ->assertOk()
            ->assertSee('<option value="suspended" selected', false);
    }

    public function test_a_submitted_value_that_is_offered_is_shown_again(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_PENDING);

        $this->showWithOldStatus($service, Service::STATUS_SUSPENDED)
            ->assertSee('<option value="suspended" selected', false)
            ->assertDontSee('<option value="pending" selected', false);
    }

    public function test_the_current_value_is_selected_without_a_submitted_value(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id, Service::STATUS_PENDING);

        $this->performAdminAction('GET', route('admin.services.show', $service), [], self::EDITOR)->assertOk()
            ->assertSee('<option value="pending" selected', false);
    }
}
