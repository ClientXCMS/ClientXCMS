<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoicePaymentIsLoggedTest extends TestCase
{
    use RefreshDatabase;

    private function pendingInvoice(): Invoice
    {
        return Invoice::factory()->create(['customer_id' => Customer::factory()->create()->id, 'status' => Invoice::STATUS_PENDING, 'total' => 10]);
    }

    private function paymentLogs(Invoice $invoice)
    {
        return ActionLog::where('action', ActionLog::INVOICE_PAID)->where('model', Invoice::class)->where('model_id', $invoice->id)->get();
    }

    public function test_marking_an_invoice_paid_from_the_admin_logs_the_payment_and_its_author(): void
    {
        $this->seed(\Database\Seeders\GatewaySeeder::class);
        $invoice = $this->pendingInvoice();

        $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), [
            'status' => Invoice::STATUS_PAID,
            'notes' => 'Bank transfer received',
            'paymethod' => 'bank_transfert',
            'fees' => 0,
            'tax' => 0,
            'currency' => 'USD',
            'due_date' => now()->toDateString(),
        ], ['admin.manage_invoices', 'admin.show_invoices'])->assertRedirect();

        $logs = $this->paymentLogs($invoice);
        $this->assertSame(1, $logs->count());
        $this->assertSame(Admin::first()->id, $logs->first()->staff_id);
    }

    public function test_an_invoice_completed_twice_logs_one_payment(): void
    {
        $invoice = $this->pendingInvoice();
        $first = Invoice::find($invoice->id);
        $second = Invoice::find($invoice->id);

        $first->complete();
        $second->complete();

        $this->assertSame(1, $this->paymentLogs($invoice)->count());
    }
}
