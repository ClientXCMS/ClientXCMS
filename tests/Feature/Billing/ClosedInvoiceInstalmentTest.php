<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ClosedInvoiceInstalmentTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $service;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Setting::updateSettings(['store_currency' => 'USD']);
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->service = $this->createServiceModel($this->customer->id, prices: ['monthly' => 10, 'annually' => 100])->refresh();
        $this->invoice = ServiceService::createRenewalInvoice($this->service, 'monthly')->fresh();
        $this->assertTrue($this->invoice->addBalance(4));
        $this->assertCustomerHas(96);
    }

    #[TestWith(['staff form'])]
    #[TestWith(['staff mass action'])]
    #[TestWith(['staff deletion'])]
    #[TestWith(['staff mass deletion'])]
    #[TestWith(['renewal removed by staff'])]
    #[TestWith(['customer'])]
    #[TestWith(['billing period changed'])]
    #[TestWith(['service cancelled'])]
    #[TestWith(['service expired'])]
    #[TestWith(['service deleted'])]
    #[TestWith(['purge'])]
    #[TestWith(['purge that deletes'])]
    #[TestWith(['service deleted with its invoice'])]
    public function test_what_a_customer_paid_from_the_balance_comes_back_once_when_the_invoice_closes_unpaid(string $path): void
    {
        $this->close($path);

        $closed = Invoice::withTrashed()->findOrFail($this->invoice->id);
        $this->assertTrue($closed->trashed() || $closed->status === Invoice::STATUS_CANCELLED);
        $this->assertCustomerHas(100);
        $this->assertNotNull($closed->balance_returned_at);
        $this->assertSame([['amount' => '4.00 USD']], $this->journal('balance_returned'));
        $movement = ActionLog::where('action', ActionLog::BALANCE_CHANGED)->where('model_id', $this->customer->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString($this->invoice->identifier(), $movement->payload['reason']);
        $this->assertSame([96.0, 100.0], $movement->entries->map(fn ($entry) => [(float) $entry->old_value, (float) $entry->new_value])->first());

        $closed->cancel();
        if (! $closed->isElectronicallyLocked()) {
            $closed->delete();
        }
        $this->assertCustomerHas(100);
    }

    private function close(string $path): void
    {
        if (in_array($path, ['staff deletion', 'staff mass deletion', 'purge that deletes', 'service deleted with its invoice'], true)) {
            $this->unissue();
        }
        $invoice = $this->invoice->fresh();
        $fields = ['status' => 'cancelled', 'due_date' => $invoice->due_date->toDateString()] + $invoice->only('notes', 'paymethod', 'fees', 'tax', 'currency', 'balance');
        $mass = fn (string $action) => $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['action' => $action, 'ids' => (string) $this->invoice->id]);
        match ($path) {
            'staff form' => $this->performAdminAction('PUT', route('admin.invoices.update', $this->invoice), $fields)->assertRedirect(),
            'staff mass action' => $mass('cancel')->assertRedirect(),
            'staff deletion' => $this->performAdminAction('DELETE', route('admin.invoices.destroy', $this->invoice))->assertRedirect(),
            'staff mass deletion' => $mass('delete')->assertRedirect(),
            'renewal removed by staff' => $this->performAdminAction('POST', route('admin.services.renew', $this->service))->assertRedirect(),
            'customer' => $this->actingAs($this->customer->fresh(), 'web')->get(route('gateways.cancel', [$this->invoice, 'none']))->assertRedirect(),
            'billing period changed' => ServiceService::createRenewalInvoice($this->service, 'annually'),
            'service cancelled' => $this->service->fresh()->cancel('Test', new \DateTime, true),
            'service expired' => $this->service->fresh()->expire(true),
            'service deleted' => $this->service->fresh()->delete(),
            'purge' => $this->purge('cancel'),
            'purge that deletes' => $this->purge('delete'),
            'service deleted with its invoice' => $this->deleteService(),
        };
    }

    private function purge(string $type): void
    {
        Setting::updateSettings(['remove_pending_invoice' => 7, 'remove_pending_invoice_type' => $type]);
        DB::table('invoices')->where('id', $this->invoice->id)->update(['created_at' => now()->subDays(8)]);
        $this->artisan('clientxcms:invoice-delete')->assertSuccessful();
    }

    private function deleteService(): void
    {
        Setting::updateSettings(['remove_pending_invoice_type' => 'delete']);
        $this->service->fresh()->delete();
    }

    // Only an invoice that is not issued can be deleted, and its total leaves out what is paid already.
    private function unissue(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['issued_at' => null, 'total' => 8]);
    }

    public function test_the_total_of_an_invoice_that_is_not_issued_is_whole_again(): void
    {
        $this->unissue();

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(100);
        $this->assertSame([12.0, 0.0], [(float) $this->invoice->fresh()->total, (float) $this->invoice->fresh()->balance]);
    }

    public function test_two_cancellations_at_the_same_time_give_the_instalment_back_once(): void
    {
        [$first, $second] = [$this->invoice->fresh(), $this->invoice->fresh()];

        $first->cancel();
        $second->cancel();

        $this->assertCustomerHas(100);
        $this->assertCount(1, $this->journal('balance_returned'));
    }

    public function test_an_invoice_opened_again_is_due_in_full_and_gives_back_only_its_new_instalment(): void
    {
        $this->invoice->fresh()->cancel();
        Invoice::whereKey($this->invoice->id)->update(['status' => Invoice::STATUS_PENDING]);
        $this->assertSame(12.0, $this->invoice->fresh()->amountDue());

        $this->assertTrue($this->invoice->fresh()->addBalance(3));
        $this->assertCustomerHas(97);
        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(100);
        $this->assertSame(['4.00 USD', '3.00 USD'], array_column($this->journal('balance_returned'), 'amount'));
    }

    public function test_an_amount_typed_by_staff_is_not_credited_to_the_customer(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['balance' => 7]);
        $sameTime = $this->invoice->fresh();

        $this->invoice->fresh()->cancel();
        $sameTime->cancel();

        $this->assertCustomerHas(100);
        $this->assertSame(3.0, (float) $this->invoice->fresh()->balance);
    }

    public function test_an_instalment_taken_off_by_staff_is_not_given_back_again(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['balance' => 1]);

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(97);
    }

    public function test_a_gateway_payment_is_reported_to_the_team_and_never_credited(): void
    {
        $this->assertTrue($this->invoice->fresh()->recordPartialPayment('pi_part', 2, 'stripe'));

        $this->invoice->fresh()->cancel();
        Invoice::whereKey($this->invoice->id)->update(['status' => Invoice::STATUS_PENDING]);
        $this->assertTrue($this->invoice->fresh()->addBalance(1));
        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(100);
        $this->assertEquals([['gateway' => 'stripe', 'external_id' => 'pi_part', 'amount' => '2.00 USD']], $this->journal(InvoiceLog::EXTRA_PAYMENT));
    }

    public function test_an_invoice_that_only_a_gateway_paid_in_part_credits_nothing(): void
    {
        $this->invoice->fresh()->cancel();
        $this->invoice = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->fresh();
        $this->assertTrue($this->invoice->recordPartialPayment('pi_only', 5, 'stripe'));

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(100);
        $this->assertSame([], $this->journal('balance_returned'));
        $this->assertEquals([['gateway' => 'stripe', 'external_id' => 'pi_only', 'amount' => '5.00 USD']], $this->journal(InvoiceLog::EXTRA_PAYMENT));
        $this->assertSame(5.0, (float) $this->invoice->fresh()->balance);
    }

    public function test_what_a_gateway_paid_is_set_aside_from_an_amount_lowered_by_staff(): void
    {
        $this->assertTrue($this->invoice->fresh()->recordPartialPayment('pi_part', 2, 'stripe'));
        DB::table('invoices')->where('id', $this->invoice->id)->update(['balance' => 2]);

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(96);
    }

    public function test_a_paid_invoice_gives_nothing_back_when_its_service_ends(): void
    {
        $this->assertTrue($this->invoice->fresh()->addBalance(8));
        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(88);
        $this->assertSame([], $this->journal('balance_returned'));
    }

    public function test_an_instalment_older_than_its_own_record_is_read_from_the_journal_of_the_customer(): void
    {
        $this->forgetRecord();
        $this->assertTrue($this->invoice->fresh()->addBalance(1));
        $this->invoice->fresh()->cancel();
        $this->assertCustomerHas(100);

        $other = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly')->fresh();
        $this->assertTrue($other->addBalance(2));
        $this->forgetRecord($other);
        $other->fresh()->cancel();
        $this->assertCustomerHas(100);
    }

    public function test_the_command_lists_then_credits_the_invoices_already_cancelled(): void
    {
        $this->forgetRecord();
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => 'cancelled']);
        $untraced = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => 'cancelled', 'currency' => 'USD', 'balance' => 5]);
        Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => 'cancelled', 'currency' => 'USD', 'balance' => 5, 'paid_at' => now()]);
        Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => 'pending', 'currency' => 'USD', 'balance' => 5]);
        $before = [DB::table('invoices')->orderBy('id')->get(), DB::table('customers')->get()];

        $this->artisan('invoices:return-instalments', ['--dry-run' => true])
            ->expectsOutputToContain("{$this->invoice->identifier()}: 4.00 USD would be credited to customer #{$this->customer->id}")
            ->expectsOutputToContain("{$untraced->identifier()}: 5.00 USD to check by hand")
            ->expectsOutputToContain('1 invoice(s) would be credited, 1 to check by hand')
            ->assertSuccessful();
        $this->assertEquals($before, [DB::table('invoices')->orderBy('id')->get(), DB::table('customers')->get()]);

        $this->artisan('invoices:return-instalments', ['--invoice' => [$untraced->id]])->expectsOutputToContain('0 invoice(s) credited, 1 to check by hand')->assertSuccessful();
        $this->assertCustomerHas(96);
        $this->artisan('invoices:return-instalments')->expectsOutputToContain('1 invoice(s) credited, 1 to check by hand')->assertSuccessful();
        $this->assertCustomerHas(100);
        $this->artisan('invoices:return-instalments')->expectsOutputToContain('0 invoice(s) credited, 1 to check by hand')->assertSuccessful();
        $this->assertCustomerHas(100);
    }

    public function test_the_command_also_credits_an_unpaid_invoice_that_was_deleted(): void
    {
        $this->forgetRecord();
        DB::table('invoices')->where('id', $this->invoice->id)->update(['deleted_at' => now()]);

        $this->artisan('invoices:return-instalments')->expectsOutputToContain('1 invoice(s) credited, 0 to check by hand')->assertSuccessful();

        $this->assertCustomerHas(100);
    }

    public function test_an_invoice_already_cancelled_is_only_credited_by_the_command(): void
    {
        $this->forgetRecord();
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => 'cancelled']);

        $this->unissue();
        $this->invoice->fresh()->cancel();
        $this->invoice->fresh()->delete();

        $this->assertCustomerHas(96);
    }

    private function forgetRecord(?Invoice $invoice = null): void
    {
        DB::table('invoices')->where('id', ($invoice ?? $this->invoice)->id)->update(['paid_from_balance' => null]);
    }

    private function journal(string $status): array
    {
        return InvoiceLog::where('invoice_id', $this->invoice->id)->where('status', $status)->orderBy('id')->get()->pluck('context')->all();
    }

    private function assertCustomerHas(float $balance): void
    {
        $this->assertSame($balance, round((float) DB::table('customers')->where('id', $this->customer->id)->value('balance'), 2));
    }
}
