<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Services\Billing\SavedPaymentService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\ReopensInvoice;
use Tests\TestCase;

class PaymentsToCheckTest extends TestCase
{
    use RefreshDatabase;
    use ReopensInvoice;

    public function test_the_dashboard_announces_the_invoices_with_a_payment_to_check(): void
    {
        [$first, $second] = [$this->invoice(), $this->invoice()];
        $first->recordMismatchedPayment('pay_1', 1, 'EUR', 'stripe');
        $first->recordUnappliedPayment('pay_2', 12, 'EUR', 'stripe');
        $second->recordUnappliedPayment('pay_3', 12, 'EUR', 'stripe');

        $this->dashboard(Permission::SHOW_INVOICES)
            ->assertSee(__('admin.dashboard.payments_to_check', ['count' => 2]))
            ->assertSee('<a class="underline" href="'.route('admin.invoices.show', $first).'">'.e(__('admin.dashboard.payments_to_check_link')).'</a>', false)
            ->assertDontSee(['pay_1', 'admin.dashboard.payments_to_check']);
        $this->dashboard(Permission::MANAGE_SETTINGS)->assertDontSee([__('admin.dashboard.payments_to_check', ['count' => 2]), route('admin.invoices.show', $first)]);
    }

    public function test_staff_check_the_payment_of_a_deleted_invoice(): void
    {
        $invoice = $this->invoice();
        $invoice->delete();
        $invoice->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        $log = $this->payment($invoice);
        $page = route('admin.invoices.show', $invoice);
        $check = route('admin.invoices.check_payment', [$invoice, $log]);

        $this->dashboard(Permission::SHOW_INVOICES)->assertSee(__('admin.dashboard.payments_to_check', ['count' => 1]))->assertSee($page);
        $this->performAdminAction('GET', $page, [], [Permission::MANAGE_SETTINGS])->assertForbidden();
        $this->performAdminAction('GET', $page, [], [Permission::SHOW_INVOICES])->assertOk()->assertSee('pay_1')->assertDontSee($check);
        $this->performAdminAction('GET', $page, [], [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])->assertOk()
            ->assertSee([__('admin.invoices.show.logs.statuses.delete_invoice'), $check]);
        $this->check($invoice, $log, Permission::SHOW_INVOICES)->assertForbidden();
        $this->check($invoice, $log)->assertRedirect()->assertSessionHas('success');

        $this->assertArrayHasKey('checked_at', $log->fresh()->context);
        $this->assertTrue(Invoice::withTrashed()->find($invoice->id)->trashed());
        $this->dashboard(Permission::SHOW_INVOICES)->assertDontSee($page);
    }

    public function test_the_page_of_a_deleted_invoice_shows_its_history_only(): void
    {
        [$invoice, $other] = [$this->invoice(), $this->invoice()];
        $invoice->delete();
        $actions = array_map(fn (string $action) => route('admin.invoices.'.$action, $invoice), ['notify', 'pdf', 'regenerate_pdf']);
        $page = fn (Invoice $invoice) => $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])->assertOk();

        $page($invoice)->assertDontSee([...$actions, 'method="POST" action="'.route('admin.invoices.update', $invoice), 'credit-note-overlay'], false);
        $page($other)->assertSee(array_map(fn (string $action) => route('admin.invoices.'.$action, $other), ['notify', 'pdf', 'regenerate_pdf']))->assertDontSee(__('admin.invoices.show.logs.statuses.delete_invoice'));
        $this->performAdminAction('GET', route('admin.invoices.show', $other->id), [], [Permission::SHOW_INVOICES])->assertOk()->assertSee($other->uuid);
    }

    public function test_the_dashboard_opens_once_an_announced_invoice_no_longer_exists(): void
    {
        [$deleted, $other] = [$this->invoice(), $this->invoice()];
        $deleted->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        $other->recordUnappliedPayment('pay_2', 12, 'EUR', 'stripe');
        $this->dashboard(Permission::SHOW_INVOICES)->assertSee(route('admin.invoices.show', $deleted));
        Invoice::whereKey($deleted->id)->forceDelete();

        $this->dashboard(Permission::SHOW_INVOICES)->assertDontSee([route('admin.invoices.show', $deleted), __('admin.dashboard.payments_to_check_link')]);
        $this->dashboard(Permission::SHOW_INVOICES)->assertSee(route('admin.invoices.show', $other))->assertSee(__('admin.dashboard.payments_to_check', ['count' => 1]));
    }

    public function test_a_line_left_without_its_invoice_is_not_announced(): void
    {
        $invoice = $this->invoice();
        $invoice->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        Schema::withoutForeignKeyConstraints(fn () => Invoice::whereKey($invoice->id)->forceDelete());

        $this->assertSame([1, 0], [InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::PAYMENT_NOT_APPLIED)->count(), InvoiceLog::paymentsToCheck()['count']]);
    }

    public function test_a_payment_that_staff_checked_is_no_longer_announced(): void
    {
        $invoice = $this->invoice();
        $invoice->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        $log = $this->payment($invoice);
        $this->dashboard(Permission::SHOW_INVOICES)->assertSee(route('admin.invoices.show', $invoice));

        $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], [Permission::SHOW_INVOICES])->assertOk()
            ->assertDontSee(__('admin.invoices.show.logs.check'));
        $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])->assertOk()
            ->assertSee(route('admin.invoices.check_payment', [$invoice, $log]))
            ->assertSee('aria-label="'.e(__('admin.invoices.show.logs.check').' : pay_1').'"', false);
        $this->check($invoice, $log)->assertRedirect()->assertSessionHas('success', __('admin.invoices.show.logs.checked'));

        $this->dashboard(Permission::SHOW_INVOICES)->assertDontSee(route('admin.invoices.show', $invoice));
        $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])
            ->assertSee(['pay_1', auth('admin')->user()->username, 'Checked By'])->assertDontSee(route('admin.invoices.check_payment', [$invoice, $log]));

        $context = $log->fresh()->context;
        $this->travel(1)->hours();
        $this->check($invoice, $log);
        $invoice->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        $this->assertSame([$context], [$this->payment($invoice)->context]);
    }

    public function test_a_payment_that_settled_its_invoice_is_no_longer_announced(): void
    {
        $invoice = $this->invoice();
        $invoice->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        $first = $this->payment($invoice);
        $page = fn () => $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])->assertOk();
        $this->dashboard(Permission::SHOW_INVOICES)->assertSee(route('admin.invoices.show', $invoice));
        $page()->assertSee(route('admin.invoices.check_payment', [$invoice, $first]));

        $this->reopen($invoice);
        $this->assertTrue($invoice->fresh()->fill(['external_id' => 'pay_1'])->complete());

        $this->dashboard(Permission::SHOW_INVOICES)->assertDontSee(route('admin.invoices.show', $invoice));
        $page()->assertSee('pay_1')->assertDontSee(route('admin.invoices.check_payment', [$invoice, $first]));

        $invoice->fresh()->recordUnappliedPayment('pay_2', 12, 'EUR', 'stripe');
        $second = $invoice->logs()->where('context->external_id', 'pay_2')->sole();
        $this->dashboard(Permission::SHOW_INVOICES)->assertSee(route('admin.invoices.show', $invoice))->assertSee(__('admin.dashboard.payments_to_check', ['count' => 1]));
        $page()->assertSee(route('admin.invoices.check_payment', [$invoice, $second]))->assertDontSee(route('admin.invoices.check_payment', [$invoice, $first]));
    }

    public function test_the_payment_that_an_invoice_names_without_its_history_is_not_announced(): void
    {
        [$settled, $other] = [$this->invoice(), $this->invoice()];
        $settled->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        $other->recordUnappliedPayment('pay_2', 12, 'EUR', 'mollie');
        Invoice::whereKey($settled->id)->update(['status' => Invoice::STATUS_PAID, 'external_id' => 'pay_1']);
        Invoice::whereKey($other->id)->update(['status' => Invoice::STATUS_PAID, 'external_id' => 'pay_2']);

        $this->assertSame(['count' => 1, 'invoice' => $other->id], InvoiceLog::paymentsToCheck());
    }

    public function test_the_page_of_an_invoice_reads_its_history_once_whatever_the_payments_to_check(): void
    {
        $reads = function (int $payments): int {
            $invoice = $this->invoice();
            foreach (range(1, $payments) as $payment) {
                $invoice->recordUnappliedPayment('pay_'.$payment, 12, 'EUR', 'stripe');
            }
            $count = 0;
            DB::listen(function (QueryExecuted $query) use (&$count) {
                $count += str_contains($query->sql, 'from `invoice_logs`') ? 1 : 0;
            });
            $this->performAdminAction('GET', route('admin.invoices.show', $invoice), [], [Permission::SHOW_INVOICES, Permission::MANAGE_INVOICES])->assertOk()->assertSee('pay_'.$payments);

            return $count;
        };

        $this->assertSame($reads(1), $reads(6));
    }

    public function test_a_payment_is_checked_by_staff_who_manage_the_invoice_it_belongs_to(): void
    {
        [$invoice, $other] = [$this->invoice(), $this->invoice()];
        $invoice->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        $log = $this->payment($invoice);
        $sent = InvoiceLog::log($invoice, InvoiceLog::SEND_INVOICE);

        $this->check($invoice, $log, Permission::SHOW_INVOICES)->assertForbidden();
        $this->check($other, $log)->assertNotFound();
        $this->check($invoice, $sent)->assertNotFound();

        $this->assertArrayNotHasKey('checked_at', $log->fresh()->context);
        $this->assertSame([], $sent->fresh()->context);
    }

    public function test_a_payment_is_announced_for_as_long_as_it_holds_back_a_charge(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        InvoiceLog::log($invoice, InvoiceLog::PAYMENT_MISMATCH, ['gateway' => 'stripe', 'external_id' => 'pay_1', 'amount' => '5.00', 'currency' => 'EUR']);
        InvoiceLog::insert(array_fill(0, 1000, ['invoice_id' => $invoice->id, 'status' => InvoiceLog::SEND_INVOICE, 'context' => '[]', 'created_at' => now()]));
        InvoiceLog::query()->update(['created_at' => now()->subYear()]);
        $this->assertSame([true, ['count' => 1, 'invoice' => $invoice->id]], [SavedPaymentService::waitsForStaff($invoice), InvoiceLog::paymentsToCheck()]);

        $this->travel(1)->hours();
        $recent = $this->invoice();
        $recent->recordUnappliedPayment('pay_3', 12, 'EUR', 'stripe');
        $this->assertSame(['count' => 2, 'invoice' => $invoice->id], InvoiceLog::paymentsToCheck());

        $this->payment($invoice)->markAsChecked($this->createAdminModel());
        $this->assertSame([false, ['count' => 1, 'invoice' => $recent->id]], [SavedPaymentService::waitsForStaff($invoice), InvoiceLog::paymentsToCheck()]);
    }

    public function test_a_line_written_before_the_last_one_read_is_announced(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $late = InvoiceLog::log($invoice, InvoiceLog::SEND_INVOICE);
        InvoiceLog::log($invoice, InvoiceLog::SEND_INVOICE);
        InvoiceLog::paymentsToCheck();

        $late->update(['status' => InvoiceLog::PAYMENT_NOT_APPLIED, 'context' => ['gateway' => 'stripe', 'external_id' => 'pay_1']]);
        InvoiceLog::forgetPaymentsToCheck();

        $this->assertSame(1, InvoiceLog::paymentsToCheck()['count']);
    }

    public function test_the_history_starts_over_after_a_restored_database(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        InvoiceLog::insert(['id' => 5_000_000, 'invoice_id' => $invoice->id, 'status' => InvoiceLog::SEND_INVOICE, 'context' => '[]']);
        InvoiceLog::paymentsToCheck();
        InvoiceLog::whereKey(5_000_000)->forceDelete();
        InvoiceLog::insert(['id' => 1_000_000, 'invoice_id' => $invoice->id, 'status' => InvoiceLog::PAYMENT_NOT_APPLIED, 'context' => '{"gateway":"stripe","external_id":"pay_1"}']);
        InvoiceLog::forgetPaymentsToCheck();

        $this->assertSame(1, InvoiceLog::paymentsToCheck()['count']);
    }

    public function test_a_line_stored_long_after_its_number_is_announced_the_next_day(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $late = InvoiceLog::log($invoice, InvoiceLog::SEND_INVOICE);
        InvoiceLog::insert(array_fill(0, 1000, ['invoice_id' => $invoice->id, 'status' => InvoiceLog::SEND_INVOICE, 'context' => '[]']));
        InvoiceLog::paymentsToCheck();
        $late->update(['status' => InvoiceLog::PAYMENT_NOT_APPLIED, 'context' => ['gateway' => 'stripe', 'external_id' => 'pay_1']]);

        $this->assertAnnouncedWithinADay($invoice);
    }

    public function test_the_payment_of_a_restored_history_longer_than_the_one_read_is_announced_the_next_day(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $read = InvoiceLog::log($invoice, InvoiceLog::SEND_INVOICE)->id;
        InvoiceLog::insert(['id' => $read + 1000, 'invoice_id' => $invoice->id, 'status' => InvoiceLog::SEND_INVOICE, 'context' => '[]']);
        InvoiceLog::paymentsToCheck();
        InvoiceLog::query()->forceDelete();
        InvoiceLog::insert(['id' => $read, 'invoice_id' => $invoice->id, 'status' => InvoiceLog::PAYMENT_NOT_APPLIED, 'context' => '{"gateway":"stripe","external_id":"pay_1"}']);
        InvoiceLog::insert(['id' => $read + 2000, 'invoice_id' => $invoice->id, 'status' => InvoiceLog::SEND_INVOICE, 'context' => '[]']);

        $this->assertAnnouncedWithinADay($invoice);
    }

    /** The dashboard is read, and the history written, all day long. */
    private function assertAnnouncedWithinADay(Invoice $invoice): void
    {
        foreach (range(1, 5) as $ignored) {
            $this->travel(5)->hours();
            InvoiceLog::log($invoice, InvoiceLog::SEND_INVOICE);
            InvoiceLog::paymentsToCheck();
        }

        $this->assertSame(['count' => 1, 'invoice' => $invoice->id], InvoiceLog::paymentsToCheck());
    }

    public function test_the_history_is_read_once(): void
    {
        $invoice = $this->invoice();
        $lines = fn (int $count, $date) => InvoiceLog::insert(array_fill(0, $count, ['invoice_id' => $invoice->id, 'status' => InvoiceLog::SEND_INVOICE, 'context' => '[]', 'created_at' => $date]));
        $lines(3000, now()->subDays(60));
        $lines(20, now());
        $row = collect($invoice->getAttributes())->except('id')->all();
        foreach (range(1, 4) as $ignored) {
            Invoice::insert(array_map(fn () => ['uuid' => (string) Str::uuid()] + $row, range(1, 500)));
        }
        foreach ([$this->invoice(), $this->invoice(), $this->invoice()] as $waiting) {
            $waiting->recordUnappliedPayment('pay_1', 12, 'EUR', 'stripe');
        }
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = [$query->sql, $query->bindings];
        });

        Cache::flush();
        $this->assertSame(3, InvoiceLog::paymentsToCheck()['count']);
        InvoiceLog::forgetPaymentsToCheck();
        $queries = [];
        $this->assertSame(3, InvoiceLog::paymentsToCheck()['count']);
        $reads = array_values(array_filter($queries, fn (array $query) => str_starts_with($query[0], 'select')));
        InvoiceLog::paymentsToCheck();

        $this->assertCount(count($reads), array_filter($queries, fn (array $query) => str_starts_with($query[0], 'select')), 'the next display reads the cache');
        $this->assertCount(6, $reads);
        foreach ($reads as [$sql, $bindings]) {
            $before = $this->rowsRead();
            DB::select($sql, $bindings);
            $this->assertLessThan(700, $this->rowsRead() - $before, $sql);
        }
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_FAILED])]
    public function test_the_page_of_the_customer_tells_that_a_payment_is_being_checked(string $status): void
    {
        [$invoice, $other] = [$this->invoice($status), $this->invoice($status)];
        $invoice->recordUnappliedPayment('pay_1', 5, 'EUR', 'stripe');
        $phrase = e(__('store.checkout.payment_to_check'));
        $pay = route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'stripe']);

        $page = $this->page($invoice)->assertSeeInOrder(['role="alert"', $phrase, $pay], false);
        $this->assertSame(1, substr_count($page->getContent(), $phrase));
        $this->page($other)->assertDontSee($phrase, false);

        $this->check($invoice, $this->payment($invoice))->assertRedirect();
        $this->page($invoice)->assertDontSee($phrase, false)->assertSee($pay);
    }

    public function test_the_page_of_a_settled_invoice_does_not_tell_that_another_payment_is_being_checked(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $invoice->recordUnappliedPayment('pay_1', 5, 'EUR', 'stripe');
        $this->assertTrue($invoice->fresh()->fill(['external_id' => 'pay_2'])->complete());

        $this->page($invoice)->assertDontSee(e(__('store.checkout.payment_to_check')), false);
    }

    public function test_the_customer_reads_once_that_a_payment_is_being_checked_after_a_refused_charge(): void
    {
        $invoice = $this->invoice(Invoice::STATUS_PENDING);
        $invoice->recordUnappliedPayment('pay_1', 5, 'EUR', 'stripe');
        $phrase = __('store.checkout.payment_to_check');

        $this->assertSame(1, substr_count($this->withSession(['error' => $phrase])->page($invoice)->getContent(), e($phrase)));
        $this->withSession(['error' => __('store.checkout.gateway_not_found')])->page($invoice)->assertSee([__('store.checkout.gateway_not_found'), $phrase]);
        $this->withSession(['warning' => __('store.checkout.payment_not_completed')])->page($invoice)->assertSee($phrase)->assertDontSee(__('store.checkout.payment_not_completed'));
    }

    private function page(Invoice $invoice): TestResponse
    {
        $level = ob_get_level();
        $page = $this->actingAs($invoice->customer)->get(route('front.invoices.show', $invoice))->assertOk();
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        return $page;
    }

    private function rowsRead(): int
    {
        return (int) collect(DB::select("show session status like 'Handler_read%'"))->sum('Value');
    }

    private function dashboard(string $permission): TestResponse
    {
        return $this->performAdminAction('GET', '/admin/dashboard', [], [$permission])->assertOk();
    }

    private function check(Invoice $invoice, InvoiceLog $log, string $permission = Permission::MANAGE_INVOICES): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.invoices.check_payment', [$invoice, $log]), [], [$permission]);
    }

    private function payment(Invoice $invoice): InvoiceLog
    {
        return $invoice->logs()->whereIn('status', [InvoiceLog::PAYMENT_MISMATCH, InvoiceLog::PAYMENT_NOT_APPLIED])->sole();
    }

    private function invoice(string $status = Invoice::STATUS_CANCELLED): Invoice
    {
        Gateway::firstOrCreate(['uuid' => 'stripe'], ['name' => 'Stripe', 'status' => 'active']);

        return Invoice::factory()->create(['customer_id' => Customer::factory()->create()->id, 'status' => $status, 'paymethod' => 'stripe', 'currency' => 'EUR', 'total' => 12, 'external_id' => null]);
    }
}
