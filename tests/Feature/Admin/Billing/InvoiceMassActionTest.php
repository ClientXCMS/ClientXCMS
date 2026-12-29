<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvoiceMassActionTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(string $status): Invoice
    {
        $invoice = Invoice::factory()->create(['status' => $status, 'customer_id' => (Customer::first() ?? $this->createCustomerModel())->id]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id]);

        return $invoice;
    }

    private function massAction(string $action, Invoice ...$invoices): void
    {
        $this->performAdminAction('POST', route('admin.invoices.mass_action'), [
            'action' => $action,
            'ids' => collect($invoices)->pluck('id')->implode(','),
        ], ['admin.manage_invoices']);
    }

    private function refusal(int $updated, string $message, Invoice ...$refused): string
    {
        return collect($refused)
            ->map(fn (Invoice $invoice) => __('admin.flash.mass_action_failed', ['id' => $invoice->id, 'message' => $message]))
            ->prepend(__('admin.flash.mass_action_summary', ['updated' => $updated, 'refused' => count($refused)]))
            ->implode('<br>');
    }

    public function test_a_kept_invoice_is_announced_as_refused(): void
    {
        $paid = $this->invoice(Invoice::STATUS_PAID);
        $refunded = $this->invoice(Invoice::STATUS_REFUNDED);
        $draft = $this->invoice(Invoice::STATUS_DRAFT);

        $this->massAction('delete', $paid, $refunded, $draft);

        $given = [$paid->id, $refunded->id, $draft->id];
        $this->assertSame([$paid->id, $refunded->id], DB::table('invoices')->whereNull('deleted_at')->whereIn('id', $given)->orderBy('id')->pluck('id')->all());
        $this->assertSame([$paid->id, $refunded->id], DB::table('invoice_items')->whereNull('deleted_at')->whereIn('invoice_id', $given)->orderBy('invoice_id')->pluck('invoice_id')->all());
        $this->assertSame(__('admin.flash.updated_elements', ['counts' => 1]), session('success'));
        $this->assertSame($this->refusal(1, __('admin.invoices.mass.not_deletable'), $paid, $refunded), session('error'));
    }

    #[DataProvider('stateActions')]
    public function test_an_invoice_already_in_the_requested_state_is_not_counted_as_updated(string $action, string $status): void
    {
        $already = $this->invoice($status);
        $pending = $this->invoice(Invoice::STATUS_PENDING);

        $this->massAction($action, $already, $pending);

        $this->assertSame([$status, $status], DB::table('invoices')->whereIn('id', [$already->id, $pending->id])->pluck('status')->all());
        $this->assertSame(__('admin.flash.updated_elements', ['counts' => 1]), session('success'));
        $this->assertSame($this->refusal(1, __('admin.invoices.mass.already_done'), $already), session('error'));
    }

    #[TestWith(['delete', 'admin.invoices.mass.not_deletable'])]
    #[TestWith(['cancel', 'admin.flash.mass_action_unknown_reason'])]
    #[TestWith(['fail', 'admin.flash.mass_action_unknown_reason'])]
    public function test_an_invoice_paid_during_the_action_is_kept_and_announced_as_refused(string $action, string $reason): void
    {
        $paid = $this->invoice(Invoice::STATUS_PENDING);
        $pending = $this->invoice(Invoice::STATUS_PENDING);
        $this->payOnceRead($paid);

        $this->massAction($action, $paid, $pending);

        $this->assertSame([Invoice::STATUS_PAID, 1], [Invoice::find($paid->id)?->status, $paid->items()->count()]);
        $this->assertNotSame(Invoice::STATUS_PENDING, Invoice::find($pending->id)?->status);
        $this->assertSame(__('admin.flash.updated_elements', ['counts' => 1]), session('success'));
        $this->assertSame($this->refusal(1, __($reason), $paid), session('error'));
    }

    public function test_an_invoice_paid_while_the_team_deletes_it_is_kept(): void
    {
        $paid = $this->invoice(Invoice::STATUS_PENDING);
        $this->payOnceRead($paid);

        $this->performAdminAction('DELETE', route('admin.invoices.destroy', $paid), [], ['admin.manage_invoices'])->assertNotFound();

        $this->assertSame([Invoice::STATUS_PAID, 1], [Invoice::find($paid->id)?->status, $paid->items()->count()]);
    }

    /** The payment is confirmed right after the request has read the invoice. */
    private function payOnceRead(Invoice $invoice): void
    {
        $read = false;
        Invoice::retrieved(function (Invoice $copy) use ($invoice, &$read) {
            if (! $read && $copy->is($invoice)) {
                $read = true;
                Invoice::whereKey($invoice->id)->toBase()->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
            }
        });
    }

    public static function stateActions(): array
    {
        return [
            'paid' => ['complete', Invoice::STATUS_PAID],
            'cancelled' => ['cancel', Invoice::STATUS_CANCELLED],
            'refunded' => ['refund', Invoice::STATUS_REFUNDED],
            'failed' => ['fail', Invoice::STATUS_FAILED],
        ];
    }
}
