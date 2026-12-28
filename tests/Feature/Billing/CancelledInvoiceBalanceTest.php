<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\ReadsInvoiceForm;
use Tests\TestCase;

/** What a customer paid from the balance on an invoice comes back once when that invoice is cancelled, whoever cancels it. */
class CancelledInvoiceBalanceTest extends TestCase
{
    use ReadsInvoiceForm, RefreshDatabase;

    private Customer $customer;

    private Service $service;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'proforma']);
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->customer->markEmailAsVerified();
        $this->service = $this->createServiceModel($this->customer->id, prices: ['monthly' => 10, 'annually' => 100])->refresh();
        $this->invoice = ServiceService::createRenewalInvoice($this->service, 'monthly')->fresh();
        $this->assertTrue($this->invoice->addBalance(4));
        $this->assertCustomerHas(96);
    }

    #[TestWith(['staff form'])]
    #[TestWith(['application api'])]
    #[TestWith(['staff mass action'])]
    #[TestWith(['renewal removed by staff'])]
    #[TestWith(['billing period changed'])]
    #[TestWith(['service cancelled'])]
    #[TestWith(['service expired'])]
    #[TestWith(['service deleted'])]
    #[TestWith(['purge'])]
    public function test_the_instalment_comes_back_once(string $path): void
    {
        $total = (float) $this->invoice->fresh()->total;

        $this->close($path);

        $closed = $this->invoice->fresh();
        $this->assertSame(Invoice::STATUS_CANCELLED, $closed->status);
        $this->assertCustomerHas(100);
        $this->assertSame([0.0, $total + 4], [(float) $closed->balance, (float) $closed->total]);
        $movement = ActionLog::where('action', ActionLog::BALANCE_CHANGED)->where('model_id', $this->customer->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString($this->invoice->identifier(), $movement->payload['reason']);

        $closed->cancel();
        $this->assertCustomerHas(100);
    }

    public function test_the_instalment_stays_on_the_invoice_of_a_customer_who_leaves_a_payment_page(): void
    {
        $before = $this->invoice->fresh()->only('status', 'balance', 'total');

        $this->actingAs($this->customer->fresh(), 'web')->get(route('gateways.cancel', [$this->invoice, 'none']))->assertRedirect();

        $this->assertCustomerHas(96);
        $this->assertSame($before, $this->invoice->fresh()->only('status', 'balance', 'total'));
    }

    private function close(string $path): void
    {
        $invoice = $this->invoice->fresh();
        $fields = ['status' => 'cancelled', 'due_date' => $invoice->due_date->toDateString()] + $invoice->only('notes', 'paymethod', 'fees', 'tax', 'currency', 'balance');
        match ($path) {
            'staff form' => $this->performAdminAction('PUT', route('admin.invoices.update', $this->invoice), $fields)->assertRedirect(),
            'application api' => $this->performAction('POST', '/api/application/invoices/'.$this->invoice->id, ['*'], $fields)->assertOk(),
            'staff mass action' => $this->performAdminAction('POST', route('admin.invoices.mass_action'), ['action' => 'cancel', 'ids' => (string) $this->invoice->id])->assertRedirect(),
            'renewal removed by staff' => $this->performAdminAction('POST', route('admin.services.renew', $this->service))->assertRedirect(),
            'billing period changed' => ServiceService::createRenewalInvoice($this->service, 'annually'),
            'service cancelled' => $this->service->fresh()->cancel('Test', new \DateTime, true),
            'service expired' => $this->service->fresh()->expire(true),
            'service deleted' => $this->service->fresh()->delete(),
            'purge' => $this->purge(),
        };
    }

    private function purge(): void
    {
        Setting::updateSettings(['remove_pending_invoice' => 7, 'remove_pending_invoice_type' => 'cancel']);
        DB::table('invoices')->where('id', $this->invoice->id)->update(['created_at' => now()->subDays(8)]);
        $this->artisan('clientxcms:invoice-delete')->assertSuccessful();
    }

    public function test_two_cancellations_at_the_same_time_give_it_back_once(): void
    {
        [$first, $second] = [$this->invoice->fresh(), $this->invoice->fresh()];

        $first->cancel();
        $second->cancel();

        $this->assertCustomerHas(100);
    }

    /** A scheduled task reads its invoices, then works on them one by one. */
    public function test_an_instalment_paid_after_the_invoice_was_read_comes_back_too(): void
    {
        $readBefore = $this->invoice->fresh();
        $this->assertTrue($this->invoice->fresh()->addBalance(2));

        $readBefore->cancel();

        $this->assertCustomerHas(100);
        $this->assertSame([0.0, 0.0], [(float) $readBefore->balance, (float) $this->invoice->fresh()->balance]);
        $this->assertSame((float) $this->invoice->fresh()->total, (float) $readBefore->total);
    }

    /** Staff note there a payment made elsewhere, a quote the discount that was agreed. */
    public function test_an_amount_that_did_not_come_from_the_balance_stays_on_the_invoice(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['balance' => 7]);

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(100);
        $this->assertSame(Invoice::STATUS_CANCELLED, $this->invoice->fresh()->status);
        $this->assertSame(3.0, (float) $this->invoice->fresh()->balance);
    }

    public function test_staff_can_lower_what_comes_back_in_the_form_that_cancels_the_invoice(): void
    {
        $invoice = $this->invoice->fresh();
        $fields = ['status' => 'cancelled', 'balance' => 1, 'due_date' => $invoice->due_date->toDateString()] + $invoice->only('notes', 'paymethod', 'fees', 'tax', 'currency');

        $this->performAdminAction('PUT', route('admin.invoices.update', $invoice), $fields)->assertRedirect();

        $this->assertCustomerHas(97);
        $this->assertSame(0.0, (float) $invoice->fresh()->balance);
    }

    /** Staff read the page, the customer pays 2 more from the balance, then staff send the form without touching the amount. */
    public function test_an_instalment_paid_after_the_form_was_opened_comes_back_too(): void
    {
        $form = $this->openForm($this->invoice->fresh());
        $this->assertTrue($this->invoice->fresh()->addBalance(2));
        $this->assertCustomerHas(94);

        $this->sendForm(['status' => 'cancelled'] + $form)->assertSessionHas('success');

        $this->assertCustomerHas(100);
        $this->assertSame([Invoice::STATUS_CANCELLED, 0.0], [$this->invoice->fresh()->status, (float) $this->invoice->fresh()->balance]);
    }

    public function test_an_instalment_paid_after_the_form_was_opened_stays_on_an_invoice_kept_open(): void
    {
        $form = $this->openForm($this->invoice->fresh());
        $this->assertTrue($this->invoice->fresh()->addBalance(2));

        $this->sendForm(['notes' => 'Changed'] + $form)->assertSessionHas('success');

        $invoice = $this->invoice->fresh();
        $this->assertSame(['Changed', 6.0, 4.0], [$invoice->notes, (float) $invoice->balance, (float) $invoice->total]);
        $this->assertCustomerHas(94);
    }

    /** An amount typed over another one than the page showed would be a guess. */
    public function test_an_amount_typed_in_a_form_opened_before_an_instalment_is_not_taken(): void
    {
        $form = $this->openForm($this->invoice->fresh());
        $this->assertTrue($this->invoice->fresh()->addBalance(2));

        $this->sendForm(['status' => 'cancelled', 'balance' => 1] + $form)->assertSessionHas('error', __('admin.invoices.changed_meanwhile'))->assertSessionMissing('success');

        $this->assertSame([Invoice::STATUS_PENDING, 6.0], [$this->invoice->fresh()->status, (float) $this->invoice->fresh()->balance]);
        $this->assertCustomerHas(94);
    }

    public function test_an_invoice_paid_for_more_than_a_half_can_be_cancelled_by_its_form(): void
    {
        $this->assertTrue($this->invoice->fresh()->addBalance(2));

        $this->sendForm(['status' => 'cancelled'] + $this->openForm($this->invoice->fresh()))->assertSessionHas('success');

        $this->assertCustomerHas(100);
    }

    public function test_an_amount_typed_in_an_up_to_date_form_is_taken(): void
    {
        $this->sendForm(['status' => 'cancelled', 'balance' => 1] + $this->openForm($this->invoice->fresh()))->assertSessionHas('success');

        $this->assertCustomerHas(97);
    }

    public function test_a_form_sent_back_for_a_mistake_still_tells_the_amount_it_showed(): void
    {
        $form = $this->openForm($this->invoice->fresh());
        $this->assertTrue($this->invoice->fresh()->addBalance(2));

        $this->assertSame(4.0, (float) $this->withSession(['_old_input' => $form])->openForm($this->invoice->fresh())['shown_balance']);
    }

    private function sendForm(array $fields): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.invoices.update', $this->invoice), $fields)->assertRedirect();
    }

    public function test_an_invoice_opened_again_gives_back_only_what_was_paid_since(): void
    {
        $this->invoice->fresh()->cancel();
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => Invoice::STATUS_PENDING]);
        $this->assertTrue($this->invoice->fresh()->addBalance(3));
        DB::table('invoices')->where('id', $this->invoice->id)->update(['balance' => 5]);

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(100);
        $this->assertSame(2.0, (float) $this->invoice->fresh()->balance);
    }

    /** What was paid is given back by a credit note. */
    public function test_a_paid_invoice_gives_nothing_back(): void
    {
        $paid = $this->invoice->fresh();
        $this->assertTrue($paid->addBalance((float) $paid->total));
        $left = (float) $this->customer->fresh()->balance;

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas($left);
        $this->assertSame(4.0, (float) $this->invoice->fresh()->balance);
    }

    #[TestWith(['form'])]
    #[TestWith(['mass action'])]
    public function test_the_amounts_of_an_issued_invoice_do_not_change(string $path): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['issued_at' => now()]);
        $amounts = $this->invoice->fresh()->only('subtotal', 'tax', 'total');

        $path === 'form' ? $this->close('staff form') : $this->close('staff mass action');

        $this->assertCustomerHas(100);
        $this->assertSame(0.0, (float) $this->invoice->fresh()->balance);
        $this->assertSame($amounts, $this->invoice->fresh()->only('subtotal', 'tax', 'total'));
    }

    public function test_the_invoice_of_a_deleted_customer_is_cancelled_without_a_credit(): void
    {
        DB::table('customers')->where('id', $this->customer->id)->update(['deleted_at' => now(), 'balance' => 0]);

        $this->invoice->fresh()->cancel();

        $this->assertCustomerHas(0);
        $this->assertSame([Invoice::STATUS_CANCELLED, 4.0], [$this->invoice->fresh()->status, (float) $this->invoice->fresh()->balance]);
    }

    private function assertCustomerHas(float $balance): void
    {
        $this->assertSame($balance, round((float) DB::table('customers')->where('id', $this->customer->id)->value('balance'), 2));
    }
}
