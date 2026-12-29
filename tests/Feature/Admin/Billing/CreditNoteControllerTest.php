<?php

namespace Tests\Feature\Admin\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A credit note puts its amount on the balance of the customer: it needs an invoice that was paid, and gives
 * back each amount once.
 */
class CreditNoteControllerTest extends TestCase
{
    use RefreshDatabase;

    private Admin $staff;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->staff = $this->createAdminWithPermissions(['admin.manage_invoices', 'admin.show_invoices']);
        $this->customer = Customer::factory()->create(['balance' => 0]);
    }

    private function invoice(string $status): Invoice
    {
        return Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => $status, 'currency' => 'EUR', 'total' => 120, 'subtotal' => 100, 'tax' => 20, 'balance' => 0, 'paid_at' => $status === Invoice::STATUS_PAID ? now() : null]);
    }

    private function issue(Invoice $invoice, float $amount): TestResponse
    {
        return $this->actingAs($this->staff, 'admin')->post(route('admin.customers.credit_notes.store', $this->customer), ['invoice_id' => $invoice->id, 'amount' => $amount]);
    }

    private function balance(): float
    {
        return (float) $this->customer->fresh()->balance;
    }

    public function test_an_invoice_that_is_not_paid_gives_no_credit(): void
    {
        foreach ([Invoice::STATUS_DRAFT, Invoice::STATUS_PENDING, Invoice::STATUS_FAILED, Invoice::STATUS_CANCELLED, Invoice::STATUS_REFUNDED] as $status) {
            $this->issue($this->invoice($status), 120)->assertSessionHas('error', __('admin.credit_notes.invoice_not_paid'));
        }

        $this->assertEqualsWithDelta(0, $this->balance(), 0.001);
        $this->assertDatabaseCount('credit_notes', 0);
    }

    public function test_a_paid_invoice_is_credited_up_to_its_total(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);

        $this->issue($invoice, 50)->assertSessionHas('success');
        $this->issue($invoice, 70)->assertSessionHas('success');
        $this->assertEqualsWithDelta(120, $this->balance(), 0.001);

        $this->issue($invoice, 1)->assertSessionHas('error');
        $this->assertEqualsWithDelta(120, $this->balance(), 0.001);
    }

    public function test_the_balance_is_credited_in_the_currency_of_the_store_only(): void
    {
        Setting::updateSettings(['store_currency' => 'EUR']);
        $yen = $this->invoice(Invoice::STATUS_PAID);
        $yen->update(['currency' => 'JPY']);

        $this->issue($yen, 100)->assertSessionHas('error', __('admin.credit_notes.other_currency', ['currency' => 'EUR', 'invoice_currency' => 'JPY']));

        $this->assertEqualsWithDelta(0, $this->balance(), 0.001);
        $this->assertDatabaseCount('credit_notes', 0);

        Setting::updateSettings(['store_currency' => 'JPY']);
        $this->issue($yen, 100)->assertSessionHas('success');
        $this->assertEqualsWithDelta(100, $this->balance(), 0.001);
        $this->assertDatabaseHas('credit_notes', ['invoice_id' => $yen->id, 'currency' => 'JPY']);
    }

    public function test_the_refusal_names_both_currencies(): void
    {
        $message = trans('admin.credit_notes.other_currency', ['currency' => 'EUR', 'invoice_currency' => 'JPY'], 'fr');

        $this->assertStringContainsString('EUR', $message);
        $this->assertStringContainsString('JPY', $message);
    }

    public function test_deleting_a_credit_note_does_not_allow_its_amount_to_be_credited_again(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);
        $this->issue($invoice, 120)->assertSessionHas('success');

        $this->actingAs($this->staff, 'admin')->delete(route('admin.credit_notes.destroy', CreditNote::firstOrFail()))->assertSessionHas('success');
        $this->assertEqualsWithDelta(120, $this->balance(), 0.001, 'the deletion leaves the balance, as the page says');

        $this->issue($invoice, 120)->assertSessionHas('error');
        $this->assertEqualsWithDelta(120, $this->balance(), 0.001);
    }

    public function test_the_invoice_is_locked_before_its_remaining_amount_is_read(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PAID);
        $steps = [];
        DB::listen(function ($query) use (&$steps) {
            if (str_contains($query->sql, 'from `invoices`') && str_contains($query->sql, 'for update')) {
                $steps[] = 'lock';
            } elseif (str_contains($query->sql, 'sum(amount + tax)')) {
                $steps[] = 'sum';
            }
        });

        $this->issue($invoice, 120)->assertSessionHas('success');

        $this->assertSame(['lock', 'sum'], $steps, 'two requests at once cannot both credit the whole invoice');
    }
}
