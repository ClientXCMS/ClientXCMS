<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** A service is suspended once it is delivered: until then, the team cancels its delivery. */
class PendingServiceSuspensionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        app()->setLocale('fr');
    }

    public function test_the_mass_action_names_each_service_left_pending_and_suspends_the_others(): void
    {
        [$first, $active, $second] = [$this->service(Service::STATUS_PENDING), $this->service(Service::STATUS_ACTIVE), $this->service(Service::STATUS_PENDING)];

        $this->performAdminAction('POST', route('admin.services.mass_action'), [
            'action' => 'suspend', 'ids' => implode(',', [$first->id, $active->id, $second->id]), 'input' => 'Abuse',
        ], ['admin.manage_services'])
            ->assertSessionHas('success', __('admin.flash.updated_elements', ['counts' => 1]))
            ->assertSessionHas('error', $this->refusal($first).'<br>'.$this->refusal($second));

        $this->assertStillPending($first);
        $this->assertStillPending($second);
        $this->assertSame([Service::STATUS_SUSPENDED, 'Abuse'], [$active->fresh()->status, $active->fresh()->suspend_reason]);
        Notification::assertSentTimes(ServiceSuspendedEmail::class, 1);
    }

    public function test_a_reason_shared_by_several_items_of_a_mass_action_is_written_once(): void
    {
        $ids = [$this->service(Service::STATUS_ACTIVE)->id, $this->service(Service::STATUS_ACTIVE)->id];

        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'deliver', 'ids' => implode(',', $ids)])
            ->assertSessionHas('error', __('provisioning.admin.services.delivery.not_pending'));
    }

    public function test_the_action_of_the_page_leaves_a_pending_service_as_it_is(): void
    {
        $service = $this->service(Service::STATUS_PENDING);

        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'suspend']), ['notify' => '1'], ['admin.manage_services'])
            ->assertSessionHas('error', __('provisioning.admin.services.status_change_failed', ['error' => $this->refusal($service)]));

        $this->assertStillPending($service);
        Notification::assertNothingSent();
    }

    public function test_the_action_of_the_page_asks_for_the_permission_to_manage_services(): void
    {
        $service = $this->service(Service::STATUS_ACTIVE);

        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'suspend']), [], ['admin.show_services'])->assertForbidden();

        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
    }

    public function test_the_form_leaves_a_pending_service_as_it_is_and_says_what_to_do(): void
    {
        $service = $this->service(Service::STATUS_PENDING);

        $this->saveForm($service, Service::STATUS_SUSPENDED)->assertJsonValidationErrors(['status' => $this->refusal($service)]);

        $this->assertStillPending($service);
        $this->assertSame('Test Service', $service->fresh()->name);
        $this->assertStringContainsString(__('provisioning.admin.services.cancel.delivery'), $this->refusal($service), 'the message names the button of the page');
    }

    #[TestWith([Service::STATUS_PENDING, Service::STATUS_PENDING])]
    #[TestWith([Service::STATUS_PENDING, Service::STATUS_ACTIVE])]
    #[TestWith([Service::STATUS_PENDING, Service::STATUS_CANCELLED])]
    #[TestWith([Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED])]
    #[TestWith([Service::STATUS_SUSPENDED, Service::STATUS_PENDING])]
    public function test_the_form_accepts_the_other_changes_of_state(string $from, string $to): void
    {
        $service = $this->service($from);

        $this->saveForm($service, $to)->assertRedirect();

        $this->assertSame($to, $service->fresh()->status);
    }

    private function service(string $status): Service
    {
        return $this->createServiceModel($this->createCustomerModel()->id, $status);
    }

    private function saveForm(Service $service, string $status): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.services.update', $service), [
            'name' => 'Edited service', 'customer_id' => $service->customer_id, 'type' => 'none', 'status' => $status,
            'currency' => 'USD', 'product_id' => 'none', 'server_id' => 'none', 'billing' => 'monthly', 'expires_at' => '2027-01-20',
            'pricing' => ['monthly' => ['price' => 10, 'setup' => 0]],
        ], ['admin.manage_services']);
    }

    private function refusal(Service $service): string
    {
        $message = __('provisioning.admin.services.suspend.pending', ['id' => $service->id]);
        $this->assertStringContainsString("n° {$service->id} ", $message);

        return $message;
    }

    private function assertStillPending(Service $service): void
    {
        $this->assertSame([Service::STATUS_PENDING, null, null], array_values($service->fresh()->only('status', 'suspended_at', 'suspend_reason')));
    }
}
