<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ServiceControllerRbacTest extends TestCase
{
    use RefreshDatabase;

    private function service(): Service
    {
        $customer = Customer::factory()->create();

        return $this->createServiceModel($customer->id);
    }

    public function test_tab_blocks_admin_without_permission(): void
    {
        $service = $this->service();
        $response = $this->performAdminAction(
            'GET',
            route('admin.services.tab', ['service' => $service, 'tab' => 'overview']),
            [],
            ['admin.show_invoices']
        );
        $response->assertStatus(403);
    }

    public function test_tab_allows_admin_with_show_services_permission(): void
    {
        $service = $this->service();
        $response = $this->performAdminAction(
            'GET',
            route('admin.services.tab', ['service' => $service, 'tab' => 'overview']),
            [],
            ['admin.show_services']
        );
        $this->assertNotEquals(403, $response->status(), 'Admin with SHOW_SERVICES must not be blocked');
    }

    public function test_renew_requires_the_permission_to_create_invoices(): void
    {
        $service = $this->service();

        $this->performAdminAction('POST', route('admin.services.renew', $service), ['invoice_id' => 'none', 'billing' => 'monthly'], ['admin.manage_services', 'admin.show_services'])->assertForbidden();

        $this->assertNull($service->fresh()->invoice_id);
    }

    public function test_renew_creates_the_invoice_for_a_role_that_can_create_invoices(): void
    {
        $service = $this->service();

        $this->performAdminAction('POST', route('admin.services.renew', $service), ['invoice_id' => 'none', 'billing' => 'monthly'], ['admin.create_invoices'])->assertRedirect();

        $this->assertNotNull($service->fresh()->invoice_id);
    }

    public function test_renew_adds_to_an_existing_invoice_with_the_permission_to_manage_invoices(): void
    {
        $service = $this->service();
        $invoice = Invoice::factory()->create(['customer_id' => $service->customer_id, 'status' => Invoice::STATUS_PENDING]);

        $this->renewOn($service, $invoice, ['admin.create_invoices'])->assertForbidden();
        $this->assertSame(0, $invoice->items()->count());

        $this->renewOn($service, $invoice, ['admin.create_invoices', 'admin.manage_invoices'])->assertRedirect()->assertSessionMissing('error');
        $this->assertSame([$service->id], $invoice->items()->where('type', 'renewal')->pluck('related_id')->all());
    }

    public function test_renew_adds_to_an_invoice_of_the_customer_of_the_service_only(): void
    {
        $service = $this->service();
        $invoice = Invoice::factory()->create(['customer_id' => Customer::factory()->create()->id, 'status' => Invoice::STATUS_PENDING]);

        $this->renewOn($service, $invoice, ['*'])->assertSessionHas('error');

        $this->assertSame(0, $invoice->items()->count());
        $this->assertNull($service->fresh()->invoice_id);
    }

    #[TestWith([Invoice::STATUS_PENDING, 1])]
    #[TestWith([Invoice::STATUS_DRAFT, 1])]
    #[TestWith([Invoice::STATUS_PAID, 0])]
    #[TestWith([Invoice::STATUS_CANCELLED, 0])]
    #[TestWith([Invoice::STATUS_REFUNDED, 0])]
    #[TestWith([Invoice::STATUS_FAILED, 0])]
    public function test_renew_adds_to_an_open_invoice_only(string $status, int $lines): void
    {
        $service = $this->service();
        $invoice = Invoice::factory()->create(['customer_id' => $service->customer_id, 'status' => $status]);

        $this->renewOn($service, $invoice, ['*'])->assertRedirect();

        $this->assertSame($lines, $invoice->items()->count());
        $this->assertSame($lines === 1 ? $invoice->id : null, $service->fresh()->invoice_id);
    }

    public function test_the_existing_invoices_are_listed_with_the_permission_to_manage_invoices(): void
    {
        $this->withoutVite();
        $service = $this->service();
        $invoice = Invoice::factory()->create(['customer_id' => $service->customer_id, 'status' => Invoice::STATUS_PENDING]);
        $option = '<option value="'.$invoice->id.'"';
        $permissions = ['admin.show_services', 'admin.create_invoices'];

        $this->performAdminAction('GET', route('admin.services.show', $service), [], $permissions)->assertOk()->assertDontSee($option, false);
        $this->performAdminAction('GET', route('admin.services.show', $service), [], [...$permissions, 'admin.manage_invoices'])->assertOk()->assertSee($option, false);
    }

    private function renewOn(Service $service, Invoice $invoice, array $permissions): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.services.renew', $service), ['invoice_id' => $invoice->id, 'billing' => 'monthly'], $permissions);
    }
}
