<?php

namespace Tests\Feature\Billing;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\Jobs\Billing\ExportAccountingDocument;
use App\Jobs\Billing\ExportAccountingPayment;
use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\AccountingExport;
use App\Models\Billing\Invoice;
use App\Models\Billing\PaymentTransaction;
use App\Services\Billing\AccountingProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\ChangingInvoiceRenderer;
use Tests\Fixtures\RecordingAccountingProvider;
use Tests\TestCase;

class AccountingExportRetryTest extends TestCase
{
    use RefreshDatabase;

    private RecordingAccountingProvider $provider;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->app->instance(ElectronicInvoiceRendererInterface::class, new ChangingInvoiceRenderer);
        Customer::factory()->create();
        $this->invoice = Invoice::factory()->create(['status' => Invoice::STATUS_PAID, 'invoice_number' => 'CTX-2026-12-0001']);
        $this->provider = new RecordingAccountingProvider('pennylane');
        app(AccountingProviderRegistry::class)->register($this->provider);
    }

    /** The export that the job of the invoice left in this state. */
    private function export(string $status, array $attributes = []): AccountingExport
    {
        $this->provider->enabled = true;
        ExportAccountingDocument::dispatch($this->invoice, 'pennylane');
        $this->provider->received = [];
        $export = AccountingExport::sole();
        $export->forceFill($attributes + ['status' => $status, 'submitted_at' => null, 'payload_sha256' => null, 'external_id' => null, 'completed_at' => null])->save();

        return $export;
    }

    private function retry(AccountingExport $export, array $permissions = [Permission::MANAGE_SETTINGS]): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.electronic-invoicing.retry', ['accounting', $export]), [], $permissions);
    }

    #[TestWith([AccountingExport::STATUS_COMPLETED, 'retry_held'])]
    #[TestWith([AccountingExport::STATUS_SUBMITTED, 'retry_held'])]
    #[TestWith([AccountingExport::STATUS_WAITING_PAYMENT, 'retry_waiting_payment'])]
    #[TestWith([AccountingExport::STATUS_PENDING, 'retry_in_progress'])]
    #[TestWith([AccountingExport::STATUS_FAILED, 'retry_in_progress'])]
    public function test_the_team_reads_why_an_export_is_not_made_again(string $status, string $message): void
    {
        $export = $this->export($status, ['submitted_at' => now()->subSeconds(599)]);

        $this->retry($export)->assertSessionHas('info', __('einvoicing.admin.dashboard.'.$message))->assertSessionMissing('success');

        $this->assertSame([], $this->provider->received);
        $this->assertSame($status, $export->fresh()->status);
    }

    #[TestWith([AccountingExport::STATUS_PENDING, 600])]
    #[TestWith([AccountingExport::STATUS_FAILED, null])]
    #[TestWith([AccountingExport::STATUS_MANUAL_REVIEW, null])]
    public function test_the_team_makes_an_export_again_once_nobody_works_on_it(string $status, ?int $seconds): void
    {
        $export = $this->export($status, ['submitted_at' => $seconds === null ? null : now()->subSeconds($seconds)]);

        $this->retry($export)->assertSessionHas('success', __('einvoicing.admin.dashboard.retry_planned'))->assertSessionMissing('info');

        $this->assertSame(['CTX-2026-12-0001'], $this->provider->received);
        $this->assertSame(AccountingExport::STATUS_COMPLETED, $export->fresh()->status);
    }

    public function test_the_permission_is_required_to_make_an_export_again(): void
    {
        $this->retry($this->export(AccountingExport::STATUS_FAILED), ['admin.manage_invoices'])->assertForbidden();

        $this->assertSame([], $this->provider->received);
    }

    /** Stopped while the provider was called, or before. */
    #[TestWith([['created_at' => '-1 day', 'submitted_at' => '-600 seconds'], true])]
    #[TestWith([['created_at' => '-1 day', 'submitted_at' => '-599 seconds'], false])]
    #[TestWith([['created_at' => '-600 seconds'], true])]
    #[TestWith([['created_at' => '-599 seconds'], false])]
    #[TestWith([['created_at' => '-600 seconds', 'payload_sha256' => 'answered'], false])]
    public function test_the_hourly_task_takes_over_an_export_that_stopped(array $attributes, bool $taken): void
    {
        $dates = array_map(fn (string $value) => $value === 'answered' ? $value : now()->modify($value), $attributes);
        $export = $this->export(AccountingExport::STATUS_PENDING, $dates);

        $this->artisan('accounting:reconcile')->assertSuccessful();
        $this->artisan('accounting:reconcile')->assertSuccessful();

        $this->assertSame($taken ? ['CTX-2026-12-0001'] : [], $this->provider->received);
        $this->assertSame($taken ? AccountingExport::STATUS_COMPLETED : AccountingExport::STATUS_PENDING, $export->fresh()->status);
    }

    /** The extension wrote the reference of the invoice, then the run stopped. */
    public function test_an_export_that_the_provider_received_is_closed_without_another_one(): void
    {
        $export = $this->export(AccountingExport::STATUS_PENDING, ['created_at' => now()->subHour(), 'submitted_at' => now()->subHour()]);
        $this->invoice->attachMetadata('pennylane_invoice_id', 'https://example.com/customer_invoices/42');

        $this->artisan('accounting:reconcile')->assertSuccessful();

        $this->assertSame([], $this->provider->received);
        $this->assertSame([AccountingExport::STATUS_COMPLETED, 'https://example.com/customer_invoices/42'], array_values($export->fresh()->only('status', 'external_id')));
    }

    private function payment(): PaymentTransaction
    {
        return PaymentTransaction::create(['uuid' => fake()->uuid(), 'invoice_id' => $this->invoice->id, 'type' => 'payment', 'amount' => 120, 'currency' => 'EUR', 'external_id' => 'pay_1', 'idempotency_key' => str_repeat('a', 64), 'occurred_at' => now()]);
    }

    private function exportPayment(PaymentTransaction $payment): ExportAccountingPayment
    {
        $job = (new ExportAccountingPayment($payment, 'pennylane'))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle']);

        return $job;
    }

    /** Two runs at once: the second one comes while the provider receives the payment. */
    public function test_a_payment_being_exported_is_left_to_the_run_in_progress(): void
    {
        $payment = $this->payment();
        $second = null;
        $this->provider->during = function () use ($payment, &$second) {
            $this->provider->during = null;
            $second = $this->exportPayment($payment);
        };

        $this->exportPayment($payment)->assertNotReleased();

        $this->assertSame(['pay_1'], $this->provider->received);
        $second->assertReleased(600);
        $this->assertSame([AccountingExport::STATUS_COMPLETED, 'pay_1'], array_values(AccountingExport::sole()->only('status', 'external_id')));
    }

    #[TestWith([AccountingExport::STATUS_COMPLETED, 1])]
    #[TestWith([AccountingExport::STATUS_SUBMITTED, 1])]
    #[TestWith([AccountingExport::STATUS_MANUAL_REVIEW, 2])]
    public function test_a_payment_is_only_exported_again_when_the_provider_does_not_keep_it(string $answer, int $times): void
    {
        $this->provider->answer = $answer;
        $payment = $this->payment();
        $this->exportPayment($payment);
        $this->travel(1)->hours();
        if ($times === 1) {
            $this->exportPayment($payment);
        }

        $this->artisan('accounting:reconcile')->assertSuccessful();
        $this->assertCount(1, $this->provider->received, 'nothing leaves twice without a request');
        $this->retry(AccountingExport::sole())->assertSessionHas($times === 1 ? 'info' : 'success');

        $this->assertCount($times, $this->provider->received);
    }

    public function test_a_payment_that_failed_is_exported_again_by_the_hourly_task(): void
    {
        $payment = $this->payment();
        $this->provider->during = fn () => throw new \RuntimeException('Timeout');
        try {
            $this->exportPayment($payment);
            $this->fail('The provider did not answer.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Timeout', $exception->getMessage());
        }
        $this->assertSame([AccountingExport::STATUS_FAILED, 'Timeout'], array_values(AccountingExport::sole()->only('status', 'last_error_message')));
        $this->provider->during = null;

        $this->artisan('accounting:reconcile')->assertSuccessful();

        $this->assertSame(['pay_1', 'pay_1'], $this->provider->received);
        $this->assertSame(AccountingExport::STATUS_COMPLETED, AccountingExport::sole()->status);
    }
}
