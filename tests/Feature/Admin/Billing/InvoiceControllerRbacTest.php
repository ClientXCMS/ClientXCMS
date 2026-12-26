<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\CustomItem;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceControllerRbacTest extends TestCase
{
    use RefreshDatabase;

    private function invoiceWithItem(): array
    {
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id]);
        $item = InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

        return [$invoice, $item];
    }

    public function test_deliver_blocks_admin_without_permission(): void
    {
        [$invoice, $item] = $this->invoiceWithItem();
        $response = $this->performAdminAction(
            'POST',
            route('admin.invoices.deliver', [$invoice, $item]),
            [],
            ['admin.show_invoices']
        );
        $response->assertStatus(403);
    }

    public function test_deliver_requires_the_delivery_permission(): void
    {
        [$invoice, $item] = $this->paidInvoiceWithCustomItem();
        $response = $this->performAdminAction(
            'POST',
            route('admin.invoices.deliver', [$invoice, $item]),
            [],
            ['admin.manage_invoices']
        );
        $response->assertStatus(403);
        $this->assertNull($item->fresh()->delivered_at);
    }

    public function test_deliver_allows_admin_with_manage_invoices_and_deliver_services_permissions(): void
    {
        [$invoice, $item] = $this->paidInvoiceWithCustomItem();
        $response = $this->performAdminAction(
            'POST',
            route('admin.invoices.deliver', [$invoice, $item]),
            [],
            ['admin.manage_invoices', 'admin.deliver_services']
        );
        $response->assertRedirect();
        $response->assertSessionHas('success', __('admin.invoices.deliveredsuccess'));
        $this->assertNotNull($item->fresh()->delivered_at);
    }

    public function test_invoice_page_hides_delivery_without_the_delivery_permission(): void
    {
        $this->seed(GatewaySeeder::class);
        [$invoice, $item] = $this->paidInvoiceWithCustomItem();
        $this->performAdminAction(
            'GET',
            route('admin.invoices.show', $invoice),
            [],
            ['admin.show_invoices', 'admin.manage_invoices']
        )
            ->assertOk()
            ->assertDontSee(route('admin.invoices.deliver', [$invoice, $item]), false);
    }

    private function paidInvoiceWithCustomItem(): array
    {
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID]);
        $item = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => CustomItem::CUSTOM_ITEM]);

        return [$invoice, $item];
    }

    public function test_export_requires_the_export_permission(): void
    {
        $this->invoiceWithItem();

        $this->performAdminAction('POST', route('admin.invoices.export'), ['format' => 'csv'], ['admin.show_invoices', 'admin.manage_invoices'])->assertForbidden();
    }

    public function test_export_gives_the_file_to_a_role_with_the_export_permission(): void
    {
        $this->invoiceWithItem();

        $this->performAdminAction('POST', route('admin.invoices.export'), ['format' => 'csv'], ['admin.export_invoices'])->assertOk()->assertDownload();
    }
}
