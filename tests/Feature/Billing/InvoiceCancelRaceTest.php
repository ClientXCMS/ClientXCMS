<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCancelled;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Basket\Basket;
use App\Services\Provisioning\ServiceService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InvoiceCancelRaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Customer::factory()->create();
    }

    private function invoice(string $status = Invoice::STATUS_PENDING): Invoice
    {
        $invoice = Invoice::factory()->create(['status' => $status, 'currency' => 'EUR', 'subtotal' => 20, 'tax' => 0, 'total' => 20, 'paid_at' => $status === Invoice::STATUS_PAID ? now() : null]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'quantity' => 1, 'unit_price_ht' => 20, 'unit_price_ttc' => 20, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 0]);

        return $invoice->fresh();
    }

    private function cancellations(Invoice $invoice): int
    {
        return $invoice->logs()->where('status', InvoiceLog::CANCEL_INVOICE)->count();
    }

    /** Two copies of the same invoice: one is paid or refunded while the other waits to be cancelled. */
    #[TestWith([Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    public function test_an_invoice_paid_or_refunded_since_it_was_read_is_not_cancelled(string $status): void
    {
        Event::fake([InvoiceCancelled::class]);
        $read = $this->invoice();
        Invoice::whereKey($read->id)->update(['status' => $status, 'paid_at' => now()]);

        $read->cancel();

        $this->assertSame($status, $read->fresh()->status);
        $this->assertSame($status, $read->status, 'the caller sees the state that was kept');
        $this->assertNull($read->items()->sole()->cancelled_at, 'the line can still be delivered');
        $this->assertSame(0, $this->cancellations($read));
        Event::assertNotDispatched(InvoiceCancelled::class);
    }

    #[TestWith([Invoice::STATUS_PENDING, Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])]
    #[TestWith([Invoice::STATUS_PAID, Invoice::STATUS_PAID])]
    public function test_an_invoice_still_open_or_known_as_paid_is_cancelled(string $read, string $stored): void
    {
        Event::fake([InvoiceCancelled::class]);
        $invoice = $this->invoice($read);
        Invoice::whereKey($invoice->id)->update(['status' => $stored]);

        $invoice->cancel();

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertNotNull($invoice->items()->sole()->cancelled_at);
        $this->assertSame(1, $this->cancellations($invoice));
        Event::assertDispatchedTimes(InvoiceCancelled::class, 1);
    }

    public function test_an_invoice_cancelled_twice_at_once_is_cancelled_once(): void
    {
        Event::fake([InvoiceCancelled::class]);
        $first = $this->invoice();
        $second = Invoice::find($first->id);

        $first->cancel();
        $second->cancel();

        $this->assertSame(Invoice::STATUS_CANCELLED, $second->status);
        $this->assertSame(1, $this->cancellations($first));
        Event::assertDispatchedTimes(InvoiceCancelled::class, 1);
    }

    public function test_a_payment_confirmed_as_soon_as_the_invoice_failed_keeps_its_lines_to_deliver(): void
    {
        $invoice = $this->invoice();
        $level = DB::transactionLevel();
        $paid = null;
        Event::listen(function (TransactionCommitted $event) use ($invoice, $level, &$paid) {
            if ($paid === null && $event->connection->transactionLevel() === $level) {
                $paid = false;
                $paid = Invoice::find($invoice->id)->fill(['external_id' => 'pay_1'])->complete();
            }
        });

        $invoice->fail();

        $this->assertSame([true, Invoice::STATUS_PAID], [$paid, $invoice->fresh()->status]);
        $this->assertNull($invoice->items()->sole()->cancelled_at);
    }

    public function test_the_lines_of_a_failed_invoice_are_cancelled(): void
    {
        $invoice = $this->invoice();

        $invoice->fail();

        $this->assertSame(Invoice::STATUS_FAILED, $invoice->fresh()->status);
        $this->assertNotNull($invoice->items()->sole()->cancelled_at);
    }

    public function test_the_state_is_read_under_a_lock(): void
    {
        $invoice = $this->invoice();
        $steps = [];
        DB::listen(function ($query) use (&$steps) {
            if (str_contains($query->sql, 'from `invoices`') || str_starts_with($query->sql, 'update `invoices`')) {
                $steps[] = str_contains($query->sql, 'for update') ? 'lock' : 'other';
            }
        });

        $invoice->cancel();

        $this->assertSame('lock', $steps[0] ?? null, 'a payment confirmed at the same time waits, or is seen');
    }

    #[TestWith(['staff form'])]
    #[TestWith(['application api'])]
    public function test_a_form_opened_before_the_payment_changes_nothing(string $path): void
    {
        Setting::updateSettings(['store_currency' => 'EUR']);
        $customer = Customer::first();
        $customer->update(['balance' => 100]);
        $invoice = $this->invoice();
        $this->assertTrue($invoice->addBalance(5));
        $before = $invoice->fresh()->only('total', 'balance', 'notes');
        $paid = false;
        Invoice::retrieved(function (Invoice $read) use ($invoice, &$paid) {
            if (! $paid && $read->is($invoice)) {
                $paid = true;
                Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
            }
        });

        $response = $this->sendForm($path, $invoice, ['balance' => 2, 'notes' => 'Changed']);

        $path === 'staff form'
            ? $response->assertRedirect()->assertSessionHas('error', __('admin.invoices.changed_meanwhile'))->assertSessionMissing('success')
            : $response->assertConflict()->assertJson(['message' => __('admin.invoices.changed_meanwhile')]);
        $this->assertTrue($paid);
        $stored = $invoice->fresh();
        $this->assertSame(Invoice::STATUS_PAID, $stored->status);
        $this->assertNotNull($stored->paid_at);
        $this->assertSame($before, $stored->only('total', 'balance', 'notes'));
        $this->assertSame(95.0, (float) $customer->fresh()->balance);
    }

    public function test_the_form_that_cancels_an_open_invoice_says_so(): void
    {
        Setting::updateSettings(['store_currency' => 'EUR']);
        Customer::first()->update(['balance' => 100]);
        $invoice = $this->invoice();
        $this->assertTrue($invoice->addBalance(5));
        $steps = [];
        DB::listen(function ($query) use (&$steps) {
            if (str_contains($query->sql, 'from `invoices`') && str_contains($query->sql, 'for update')) {
                $steps[] = 'lock';
            } elseif (str_starts_with($query->sql, 'update `invoices`')) {
                $steps[] = 'write';
            }
        });

        $this->sendForm('staff form', $invoice, ['notes' => 'Changed', 'balance' => 2])->assertSessionHas('success')->assertSessionMissing('error');

        $this->assertSame([Invoice::STATUS_CANCELLED, 'Changed'], array_values($invoice->fresh()->only('status', 'notes')));
        $this->assertSame('lock', $steps[0] ?? null, 'the balance is written once the state is sure');
        $this->assertStringContainsString('Rien', trans('admin.invoices.changed_meanwhile', [], 'fr'));
    }

    /** The renewal of a service locks the service, then its invoice: the form takes them in the same order, so that one waits for the other. */
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function test_the_form_that_cancels_a_renewal_holds_its_service_first(bool $linked, bool $recorded): void
    {
        Setting::updateSettings(['store_currency' => 'USD', 'store_vat_enabled' => false, 'billing_mode' => 'proforma']);
        $service = $this->createServiceModel(Customer::first()->id)->refresh();
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly')->fresh();
        if (! $linked) {
            $service->update(['invoice_id' => null]);
        }
        if (! $recorded) {
            ServiceRenewals::where('invoice_id', $invoice->id)->delete();
        }
        $level = DB::transactionLevel();
        $steps = [];
        $this->follow($service, $steps);
        $eventLevels = [];
        Event::listen(InvoiceCancelled::class, function () use (&$eventLevels) {
            $eventLevels[] = DB::transactionLevel();
        });

        $this->sendForm('staff form', $invoice, ['currency' => 'USD'])->assertSessionHas('success');

        $this->assertSame(['lock services', 'lock invoices'], array_slice($steps, 0, 2));
        $this->assertSame($linked, in_array('write services', $steps, true), 'the service leaves the invoice before a renewal can link it to the next one');
        $this->assertSame([$level], $eventLevels, 'the extensions are told one time, after the cancellation is stored');
        $this->assertSame([Invoice::STATUS_CANCELLED, null], [$invoice->fresh()->status, $service->fresh()->invoice_id]);
    }

    #[TestWith(['cancel'])]
    #[TestWith(['cleaning that cancels'])]
    #[TestWith(['cleaning that deletes'])]
    #[TestWith(['staff form that fails it'])]
    #[TestWith(['mass action that fails it'])]
    #[TestWith(['payment that fails'])]
    #[TestWith(['payment that fails while it is awaited'])]
    public function test_whatever_closes_a_renewal_holds_its_service_first(string $way): void
    {
        Setting::updateSettings(['store_currency' => 'USD', 'store_vat_enabled' => false, 'billing_mode' => 'proforma', 'remove_pending_invoice' => 30, 'remove_pending_invoice_type' => $way === 'cleaning that deletes' ? 'delete' : 'cancel']);
        $service = $this->createServiceModel(Customer::first()->id)->refresh();
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly')->fresh();
        Invoice::whereKey($invoice->id)->update(['created_at' => now()->subDays(60)]);
        $steps = [];
        $this->follow($service, $steps);

        match ($way) {
            'cancel' => $invoice->cancel(),
            'payment that fails' => $invoice->fail(),
            'payment that fails while it is awaited' => $invoice->failUnlessPaid(),
            'mass action that fails it' => $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['action' => 'fail', 'ids' => (string) $invoice->id])->assertRedirect(),
            'staff form that fails it' => $this->sendForm('staff form', $invoice, ['currency' => 'USD', 'status' => Invoice::STATUS_FAILED])->assertSessionHas('success'),
            default => $this->artisan('clientxcms:invoice-delete')->assertSuccessful(),
        };

        $this->assertSame(['lock services', 'lock invoices'], array_slice($steps, 0, 2));
        $fails = str_contains($way, 'fails');
        $this->assertSame($fails, (bool) Invoice::find($invoice->id)?->canPay(), 'a failed invoice can still be paid');
        $this->assertSame($fails ? $invoice->id : null, $service->fresh()->invoice_id);
    }

    /** An extension that replaces an invoice keeps the basket of the customer. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_basket_is_only_closed_with_its_invoice_when_asked(bool $clearBasket): void
    {
        $customer = Customer::first();
        $this->actingAs($customer, 'web');
        $basket = Basket::create(['user_id' => $customer->id, 'uuid' => 'cancelled', 'ip_address' => '127.0.0.1']);
        $invoice = $this->invoice();
        $invoice->attachMetadata('basket', $basket->id);

        $invoice->cancel($clearBasket);

        $this->assertSame($clearBasket, $basket->fresh()->completed_at !== null);
    }

    /** Collects what the transactions to come do with the invoices and with this service, in order. */
    private function follow(Service $service, array &$steps): void
    {
        $level = DB::transactionLevel();
        DB::listen(function ($query) use (&$steps, $level, $service) {
            $table = preg_match('/^(?:select .* from|update) `(services|invoices)`/', $query->sql, $match) ? $match[1] : null;
            if ($table && DB::transactionLevel() > $level && ($table === 'invoices' || in_array($service->id, $query->bindings) || str_contains($query->sql, 'in ('.$service->id.')'))) {
                $steps[] = (str_contains($query->sql, 'for update') ? 'lock ' : (str_starts_with($query->sql, 'update') ? 'write ' : 'read ')).$table;
            }
        });
    }

    private function sendForm(string $path, Invoice $invoice, array $data): TestResponse
    {
        $data += ['status' => Invoice::STATUS_CANCELLED, 'notes' => 'Note', 'paymethod' => 'none', 'fees' => 0, 'tax' => 0, 'currency' => 'EUR', 'due_date' => now()->addWeek()->toDateString()];

        return $path === 'staff form'
            ? $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), $data)
            : $this->performAction('POST', '/api/application/invoices/'.$invoice->id, ['*'], $data);
    }
}
