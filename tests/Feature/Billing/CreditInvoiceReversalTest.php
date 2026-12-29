<?php

namespace Tests\Feature\Billing;

use App\Billing\Items\AddFundInvoiceItem;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use Database\Seeders\GatewaySeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CreditInvoiceReversalTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['store_currency' => 'USD']);
        $this->customer = Customer::factory()->create(['balance' => 10]);
        $this->invoice = Invoice::factory()->create(['customer_id' => $this->customer->id, 'invoice_number' => 'CTX-2026-12-0001', 'status' => Invoice::STATUS_PENDING, 'currency' => 'USD', 'balance' => 0, 'subtotal' => 50, 'tax' => 0, 'total' => 50]);
        InvoiceItem::factory()->create(['invoice_id' => $this->invoice->id, 'type' => 'add_fund', 'quantity' => 1, 'unit_price_ht' => 50, 'unit_price_ttc' => 50, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0]);
    }

    #[TestWith(['refund'])]
    #[TestWith(['cancel'])]
    #[TestWith(['fail'])]
    public function test_closing_a_paid_credit_invoice_takes_its_credit_back_once(string $close): void
    {
        $this->pay();
        $this->assertCustomerHas(60);
        $stale = Invoice::find($this->invoice->id);
        $locked = [];
        DB::listen(function (QueryExecuted $query) use (&$locked) {
            if (preg_match('/from `(\w+)`.* for update$/', $query->sql, $table)) {
                $locked[] = $table[1];
            }
        });

        $this->invoice->$close();

        // The delivery of the credit locks the same rows in the same order.
        $this->assertSame([...($close === 'cancel' ? ['services'] : []), 'invoices', 'invoice_items', 'customers'], array_values(array_unique($locked)));

        $this->assertCustomerHas(10);
        $this->assertSame([['amount' => '50.00 USD', 'missing' => '0.00 USD']], $this->journal());
        $movement = ActionLog::where('action', ActionLog::BALANCE_CHANGED)->where('model_id', $this->customer->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString($this->invoice->identifier(), $movement->payload['reason']);
        $this->assertSame([60.0, 10.0], $movement->entries->map(fn ($entry) => [(float) $entry->old_value, (float) $entry->new_value])->first());

        $stale->$close();
        $closings = InvoiceLog::where('invoice_id', $this->invoice->id)->whereIn('status', [InvoiceLog::REFUND_INVOICE, InvoiceLog::FAILED_INVOICE])->pluck('status')->all();
        $this->assertSame(['refund' => [InvoiceLog::REFUND_INVOICE], 'cancel' => [], 'fail' => [InvoiceLog::FAILED_INVOICE]][$close], $closings);
        $this->invoice->fresh()->cancel();
        $this->invoice->fresh()->refund();
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->assertCustomerHas(10);
        $this->assertCount(1, $this->journal());
    }

    public function test_a_credit_already_spent_is_taken_back_up_to_what_is_left_and_the_rest_is_reported(): void
    {
        $this->pay();
        $this->assertTrue($this->customer->fresh()->tryDeductBalance(40));

        $page = $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice), [], ['admin.show_invoices', 'admin.manage_invoices'])->assertOk();
        $page->assertSee(__('admin.invoices.credit_taken_back', ['amount' => formatted_price(20, 'USD')]));
        $page->assertSee(__('admin.invoices.credit_already_spent', ['amount' => formatted_price(30, 'USD')]));
        $this->assertCustomerHas(20);

        foreach (['refund', 'cancel', 'fail'] as $action) {
            $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['action' => $action, 'ids' => (string) $this->invoice->id], ['admin.manage_invoices'])
                ->assertSessionHas('error', fn (string $error) => str_contains($error, __('admin.invoices.mass.credit_spent')));
        }
        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
        $this->assertCustomerHas(20);

        $stored = $this->invoice->fresh();
        $form = ['status' => 'refunded', 'paymethod' => $stored->paymethod, 'notes' => $stored->notes, 'fees' => 0, 'tax' => 0, 'currency' => 'USD', 'due_date' => $stored->due_date->format('Y-m-d H:i:s')];
        $this->performAdminAction('PUT', route('admin.invoices.update', $this->invoice), $form, ['admin.show_invoices'])->assertForbidden();
        $this->assertCustomerHas(20);
        $this->performAdminAction('PUT', route('admin.invoices.update', $this->invoice), $form, ['admin.manage_invoices'])->assertSessionHasNoErrors();

        $this->assertSame(Invoice::STATUS_REFUNDED, $this->invoice->fresh()->status);
        $this->assertCustomerHas(0);
        $this->assertSame([['amount' => '20.00 USD', 'missing' => '30.00 USD']], $this->journal());
        $this->performAdminAction('GET', route('admin.invoices.show', $this->invoice), [], ['admin.show_invoices', 'admin.manage_invoices'])->assertOk()->assertDontSee('credit-taken-back');
    }

    public function test_closing_an_invoice_whose_credit_was_not_given_leaves_the_balance(): void
    {
        $this->invoice->cancel();

        $this->assertCustomerHas(10);
        $this->assertSame([], $this->journal());
    }

    #[TestWith(['refund'])]
    #[TestWith(['cancel'])]
    #[TestWith(['fail'])]
    public function test_an_invoice_paid_again_after_its_closing_gives_its_credit_again_once(string $close): void
    {
        $this->pay();
        $this->invoice->$close();
        $this->assertCustomerHas(10);

        $this->pay();
        $this->artisan('invoices:delivery')->assertSuccessful();

        $this->assertCustomerHas(60);
    }

    public function test_a_credit_is_not_given_for_an_invoice_closed_meanwhile(): void
    {
        $this->invoice->complete(false, allowClosed: true);
        $line = InvoiceItem::where('invoice_id', $this->invoice->id)->with('invoice')->sole();
        InvoiceItem::whereKey($line->id)->update(['delivered_at' => null]);
        Customer::whereKey($this->customer->id)->update(['balance' => 10]);
        $this->invoice->fresh()->refund();

        $line->delivered_at = null;
        $this->assertFalse((new AddFundInvoiceItem)->tryDeliver($line));

        $this->assertCustomerHas(10);
    }

    public function test_a_credit_line_gives_its_total_and_gives_back_what_it_gave(): void
    {
        InvoiceItem::query()->update(['quantity' => 3, 'unit_price_ht' => 20]);
        $this->pay();
        $this->assertCustomerHas(70);
        $this->assertSame([60.0, 0.0], $this->invoice->creditToTakeBack());

        $this->invoice->refund();

        $this->assertCustomerHas(10);
        $this->assertSame([['amount' => '60.00 USD', 'missing' => '0.00 USD']], $this->journal());
    }

    public function test_a_credit_line_delivered_before_gives_back_its_unit_price_only(): void
    {
        InvoiceItem::query()->update(['quantity' => 3, 'unit_price_ht' => 20, 'delivered_at' => now()]);
        Invoice::whereKey($this->invoice->id)->update(['status' => Invoice::STATUS_PAID]);
        Customer::whereKey($this->customer->id)->update(['balance' => 90]);

        $this->invoice->fresh()->refund();

        $this->assertCustomerHas(70);
    }

    #[TestWith([ActionLog::class, 'creating'])]
    #[TestWith([InvoiceItem::class, 'updating'])]
    public function test_a_credit_whose_delivery_stops_midway_is_given_once(string $model, string $event): void
    {
        $this->invoice->complete(false, allowClosed: true);
        $line = InvoiceItem::sole();
        $stop = true;
        $model::$event(function () use (&$stop) {
            throw_if($stop, new \RuntimeException('Stopped'));
        });

        $error = rescue(fn () => (new AddFundInvoiceItem)->tryDeliver($line), fn (\Throwable $e) => $e->getMessage(), false);

        $this->assertSame('Stopped', $error);
        $this->assertCustomerHas(10);
        $this->assertNull(InvoiceItem::sole()->delivered_at);
        $stop = false;
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->assertCustomerHas(60);
    }

    public function test_a_failed_attempt_leaves_an_invoice_paid_meanwhile_and_its_credit(): void
    {
        $attempt = Invoice::find($this->invoice->id);
        $this->pay();

        $attempt->fail();

        $this->assertSame([Invoice::STATUS_PAID, Invoice::STATUS_PAID], [$attempt->status, $this->invoice->fresh()->status]);
        $this->assertCustomerHas(60);
        $this->assertNull(InvoiceItem::sole()->cancelled_at);
    }

    private function pay(): void
    {
        $this->invoice = $this->invoice->fresh();
        $this->invoice->complete(false, allowClosed: true);
        $this->artisan('invoices:delivery')->assertSuccessful();
        $this->invoice = $this->invoice->fresh();
    }

    private function journal(): array
    {
        return InvoiceLog::where('invoice_id', $this->invoice->id)->where('status', 'credit_taken_back')->get()->pluck('context')->all();
    }

    private function assertCustomerHas(float $balance): void
    {
        $this->assertSame($balance, (float) $this->customer->fresh()->balance);
    }
}
