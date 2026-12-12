<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Mail\Service\ServiceSuspendedEmail;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ServiceSuspendReasonTest extends TestCase
{
    use RefreshDatabase;

    private const UNSPECIFIED = 'client.alerts.reason_not_specified';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(EmailTemplateSeeder::class);
    }

    public function test_a_service_suspended_without_reason_says_so_in_the_language_of_the_reader(): void
    {
        $service = $this->activeService();

        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'suspend']), ['notify' => '1']);

        $service->refresh();
        $this->assertSame(Service::STATUS_SUSPENDED, $service->status);
        $this->assertSame(self::UNSPECIFIED, $service->suspend_reason);
        $this->assertSame(__('client.alerts.reason_not_specified'), $service->suspendReasonLabel());
        $this->assertFalse($service->canBeUnsuspendedByRenewal());
        $email = $this->suspensionEmail($service);
        $this->assertStringNotContainsString('No reason provided', $email);
        $this->assertStringNotContainsString(self::UNSPECIFIED, $email);
        $this->assertStringContainsString(__('client.alerts.reason_not_specified'), $email);
    }

    public function test_a_suspension_email_built_without_a_reason_has_no_reason_line(): void
    {
        $service = $this->activeService();

        $email = (string) (new ServiceSuspendedEmail($service))->toMail($service->customer)->render();

        $this->assertStringNotContainsString('No reason provided', $email);
        $this->assertStringNotContainsString(__('client.alerts.reason_not_specified'), $email);
    }

    public function test_a_reason_that_reads_zero_is_kept(): void
    {
        $service = $this->activeService();
        $massService = $this->activeService();

        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'suspend']), ['reason' => '0']);
        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'suspend', 'ids' => (string) $massService->id, 'input' => '0']);

        $this->assertSame('0', $service->fresh()->suspend_reason);
        $this->assertSame('0', $massService->fresh()->suspend_reason);
    }

    public function test_a_service_suspended_with_a_reason_keeps_it(): void
    {
        $service = $this->activeService();

        $this->performAdminAction('POST', route('admin.services.action', ['service' => $service, 'action' => 'suspend']), ['notify' => '1', 'reason' => 'Unpaid invoices']);

        $service->refresh();
        $this->assertSame('Unpaid invoices', $service->suspend_reason);
        $this->assertStringContainsString('Unpaid invoices', $this->suspensionEmail($service));
    }

    public function test_a_mass_suspension_without_reason_is_marked_as_decided_by_staff(): void
    {
        $service = $this->activeService();
        $witness = $this->activeService();

        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'suspend', 'ids' => (string) $service->id]);
        $this->performAdminAction('POST', route('admin.services.mass_action'), ['action' => 'suspend', 'ids' => (string) $witness->id, 'input' => 'Unpaid invoices']);

        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        $this->assertSame(self::UNSPECIFIED, $service->fresh()->suspend_reason);
        $this->assertFalse($service->fresh()->canBeUnsuspendedByRenewal());
        $this->assertSame('Unpaid invoices', $witness->fresh()->suspend_reason);
    }

    private function activeService(): Service
    {
        return $this->createServiceModel(Customer::factory()->create()->id, 'active');
    }

    private function suspensionEmail(Service $service): string
    {
        $sent = null;
        Notification::assertSentTo($service->customer, ServiceSuspendedEmail::class, function (ServiceSuspendedEmail $notification) use (&$sent) {
            $sent = $notification;

            return true;
        });

        return (string) $sent->toMail($service->customer)->render();
    }
}
