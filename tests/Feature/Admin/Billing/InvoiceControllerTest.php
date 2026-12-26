<?php

namespace Tests\Feature\Admin\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Mail\Invoice\InvoiceCreatedEmail;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Billing\CustomItem;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

class InvoiceControllerTest extends \Tests\TestCase
{
    use RefreshDatabase;

    public function test_admin_invoice_index(): void
    {
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $response = $this->actingAs($admin, 'admin')->get(route('admin.invoices.index'));
        $response->assertStatus(200);
    }

    public function test_admin_invoice_view(): void
    {
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id]);
        $response = $this->actingAs($admin, 'admin')->get(route('admin.invoices.show', ['invoice' => $invoice->id]));
        $response->assertStatus(200);
    }

    public function test_admin_can_add_product_line_to_draft_invoice(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $product = $this->createProductModel();
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_DRAFT,
            'subtotal' => 0,
            'tax' => 0,
            'total' => 0,
            'currency' => 'EUR',
        ]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.draft', ['invoice' => $invoice->id]), [
            'name' => 'Admin product line',
            'description' => 'Line added from admin',
            'unit_price_ttc' => 120,
            'unit_setup_ttc' => 30,
            'quantity' => 2,
            'related' => 'product',
            'related_id' => $product->id,
            'billing' => 'monthly',
        ]);

        $response->assertStatus(302)->assertSessionHas('success');

        $invoice->refresh();
        $this->assertCount(1, $invoice->items);
        $item = $invoice->items->first();
        $expectedUnitHt = TaxesService::getPriceWithoutVat(120);
        $expectedSetupHt = TaxesService::getPriceWithoutVat(30);
        $expectedSubtotal = ($expectedUnitHt + $expectedSetupHt) * 2;
        $expectedTax = TaxesService::getTaxAmount($expectedSubtotal, tax_percent());

        $this->assertSame('service', $item->type);
        $this->assertSame($product->id, $item->related_id);
        $this->assertEqualsWithDelta($expectedSubtotal, $invoice->subtotal, 0.01);
        $this->assertEqualsWithDelta($expectedTax, $invoice->tax, 0.01);
        $this->assertEqualsWithDelta($expectedSubtotal + $expectedTax, $invoice->total, 0.01);
    }

    public function test_admin_can_add_custom_item_with_expected_totals(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_DRAFT,
            'subtotal' => 0,
            'tax' => 0,
            'total' => 0,
            'currency' => 'EUR',
        ]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.draft', ['invoice' => $invoice->id]), [
            'name' => 'Custom line',
            'description' => 'Manual custom item',
            'unit_price_ttc' => 50,
            'unit_setup_ttc' => 10,
            'quantity' => 1,
            'related' => 'custom_item',
            'related_id' => 0,
        ]);

        $response->assertStatus(302)->assertSessionHas('success');

        $invoice->refresh();
        $this->assertCount(1, $invoice->items);
        $item = $invoice->items->first();
        $expectedUnitHt = TaxesService::getPriceWithoutVat(50);
        $expectedSetupHt = TaxesService::getPriceWithoutVat(10);
        $expectedSubtotal = $expectedUnitHt + $expectedSetupHt;
        $expectedTax = TaxesService::getTaxAmount($expectedSubtotal, tax_percent());

        $this->assertSame(CustomItem::CUSTOM_ITEM, $item->type);
        $this->assertEqualsWithDelta($expectedSubtotal, $invoice->subtotal, 0.01);
        $this->assertEqualsWithDelta($expectedTax, $invoice->tax, 0.01);
        $this->assertEqualsWithDelta($expectedSubtotal + $expectedTax, $invoice->total, 0.01);
    }

    public function test_admin_can_delete_item_from_draft_invoice(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_DRAFT,
        ]);
        $invoiceItem = InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'quantity' => 1,
            'unit_price_ttc' => 20,
            'unit_price_ht' => TaxesService::getPriceWithoutVat(20),
            'unit_setup_ttc' => 0,
            'unit_setup_ht' => 0,
        ]);
        $invoice->recalculate();

        $response = $this->actingAs($admin, 'admin')->delete(route('admin.invoices.deleteitem', [
            'invoice' => $invoice->id,
            'invoiceItem' => $invoiceItem->id,
        ]));

        $response->assertStatus(302)->assertSessionHas('success');

        $invoice->refresh();
        $this->assertCount(0, $invoice->items);
        $this->assertEqualsWithDelta(0, $invoice->subtotal, 0.01);
        $this->assertEqualsWithDelta(0, $invoice->tax, 0.01);
        $this->assertEqualsWithDelta(0, $invoice->total, 0.01);
    }

    public function test_admin_can_notify_invoice(): void
    {
        Notification::fake();
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.notify', ['invoice' => $invoice->id]));
        $response->assertStatus(302)->assertSessionHas('success');
        Notification::assertSentTo($customer, InvoiceCreatedEmail::class);
    }

    private function notifyAs(array $permissions): Customer
    {
        Notification::fake();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING]);
        $this->performAdminAction('POST', route('admin.invoices.notify', ['invoice' => $invoice->id]), [], $permissions);

        return $customer;
    }

    public function test_notify_invoice_needs_the_manage_permission(): void
    {
        $this->notifyAs(['admin.show_invoices']);

        Notification::assertNothingSent();
    }

    public function test_notify_invoice_with_the_manage_permission_sends_the_email(): void
    {
        $customer = $this->notifyAs(['admin.manage_invoices']);

        Notification::assertSentTo($customer, InvoiceCreatedEmail::class);
    }

    public function test_notify_invoice_by_get_does_not_send_the_email(): void
    {
        Notification::fake();
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING]);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.invoices.notify', ['invoice' => $invoice->id]));

        Notification::assertNothingSent();
        $this->assertContains($response->status(), [404, 405]);
    }

    public function test_admin_can_validate_invoice(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_DRAFT,
        ]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.validate', ['invoice' => $invoice->id]));

        $response->assertStatus(302)->assertSessionHas('success');
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->refresh()->status);
    }

    public function test_admin_can_set_invoice_to_draft(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PENDING,
        ]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.edit', ['invoice' => $invoice->id]));

        $response->assertStatus(302)->assertSessionHas('success');
        $this->assertSame(Invoice::STATUS_DRAFT, $invoice->refresh()->status);
    }

    public function test_admin_can_cancel_invoice_item(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID]);
        $invoiceItem = InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.cancelitem', [
            'invoice' => $invoice->id,
            'invoiceItem' => $invoiceItem->id,
        ]));

        $response->assertStatus(302)->assertSessionHas('success');
    }

    public function test_admin_can_pay_invoice(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PENDING,
            'total' => 10,
        ]);

        $sourceId = 'test-source';
        $sourceIdInCache = 'payment_methods_'.$customer->id;
        $sourceDTO = new PaymentMethodSourceDTO($sourceId, 'Visa', '1234', '12', '2025', $customer->id, 'balance');

        \Illuminate\Support\Facades\Cache::forever($sourceIdInCache, collect([$sourceId => $sourceDTO]));

        // We need to ensure GatewayService::getAvailable() is not cached or includes our balance gateway
        \App\Services\Store\GatewayService::forgotAvailable();

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.pay', ['invoice' => $invoice->id]), [
            'source' => $sourceId,
        ]);

        $response->assertStatus(302);
    }

    public function test_admin_can_deliver_item(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID]);
        $invoiceItem = InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.invoices.deliver', [
            'invoice' => $invoice->id,
            'invoiceItem' => $invoiceItem->id,
        ]));

        $response->assertStatus(302)->assertSessionHas('success');
    }

    public function test_admin_can_view_pdf(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $admin = Admin::first();
        $customer = Customer::factory()->create();
        $invoice = Invoice::factory()->create(['customer_id' => $customer->id, 'invoice_number' => 'CTX-2024-05-0001']);

        $response = $this->actingAs($admin, 'admin')->get(route('admin.invoices.pdf', ['invoice' => $invoice->id]));

        $response->assertStatus(200)->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_invoice_items_are_only_reachable_through_their_own_invoice(): void
    {
        $customer = Customer::factory()->create();
        $draft = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_DRAFT]);
        $paid = Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PAID]);
        $item = InvoiceItem::factory()->create([
            'invoice_id' => $paid->id, 'quantity' => 1, 'unit_price_ht' => 50, 'unit_price_ttc' => 60,
            'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'custom_item', 'related_id' => 0,
        ]);
        $paid->recalculate();
        $totalBefore = (float) $paid->fresh()->total;
        $through = ['invoice' => $draft->id, 'invoiceItem' => $item->id];
        $line = ['quantity' => 1, 'unit_price_ht' => 0, 'unit_price_ttc' => 0, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'name' => 'Line'];

        $this->performAdminAction('PATCH', route('admin.invoices.updateitem', $through), $line, ['admin.manage_invoices'])->assertNotFound();
        $this->performAdminAction('POST', route('admin.invoices.cancelitem', $through), [], ['admin.manage_invoices'])->assertNotFound();
        $this->performAdminAction('POST', route('admin.invoices.deliver', $through), [], ['admin.manage_invoices', 'admin.deliver_services'])->assertNotFound();
        $this->performAdminAction('DELETE', route('admin.invoices.deleteitem', $through), [], ['admin.manage_invoices'])->assertNotFound();

        $this->assertNotSoftDeleted('invoice_items', ['id' => $item->id]);
        $this->assertSame(50.0, (float) $item->fresh()->unit_price_ht);
        $this->assertNull($item->fresh()->cancelled_at);
        $this->assertSame($totalBefore, (float) $paid->fresh()->total);
    }
}
