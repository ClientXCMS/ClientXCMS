<?php

namespace Tests\Feature\Billing;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\Jobs\Billing\ExportAccountingDocument;
use App\Models\Account\Customer;
use App\Models\Billing\AccountingExport;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Services\Billing\AccountingProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\ChangingInvoiceRenderer;
use Tests\Fixtures\RecordingAccountingProvider;
use Tests\TestCase;

class AccountingCreditNoteExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ElectronicInvoiceRendererInterface::class, new ChangingInvoiceRenderer);
        Customer::factory()->create();
    }

    private function provider(string $key = 'pennylane'): RecordingAccountingProvider
    {
        $provider = new RecordingAccountingProvider($key);
        app(AccountingProviderRegistry::class)->register($provider);

        return $provider;
    }

    private function exportedInvoice(string $reference = 'pennylane_invoice_id'): Invoice
    {
        $invoice = Invoice::factory()->create(['status' => Invoice::STATUS_PAID, 'subtotal' => 100, 'tax' => 20, 'total' => 120, 'currency' => 'EUR']);
        $invoice->attachMetadata($reference, 'https://example.com/customer_invoices/42');

        return $invoice;
    }

    private function creditNote(Invoice $invoice, string $number): CreditNote
    {
        return CreditNote::create(['credit_note_number' => $number, 'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'amount' => 100, 'tax' => 20, 'currency' => 'EUR']);
    }

    #[TestWith(['pennylane', 'pennylane_invoice_id'])]
    #[TestWith(['abby', 'abby_income_book_id'])]
    public function test_a_credit_note_is_exported_when_its_invoice_already_was(string $key, string $reference): void
    {
        $provider = $this->provider($key);
        $invoice = $this->exportedInvoice($reference);

        ExportAccountingDocument::dispatch($invoice, $key);
        $this->assertSame([], $provider->received, 'the invoice is known to the accounting already');

        $creditNote = $this->creditNote($invoice, 'AV-1');

        $this->assertSame(['AV-1'], $provider->received);
        $export = AccountingExport::sole();
        $this->assertTrue($export->exportable->is($creditNote));
        $this->assertSame(['credit_note', AccountingExport::STATUS_COMPLETED], [$export->event_type, $export->status]);
    }

    public function test_the_credit_notes_left_out_are_exported_on_request_and_once(): void
    {
        $invoice = $this->exportedInvoice();
        $this->creditNote($invoice, 'AV-1');
        $deleted = $this->creditNote($invoice, 'AV-DELETED');
        $deleted->delete();
        $this->creditNote(Invoice::factory()->create(['status' => Invoice::STATUS_PAID]), 'AV-OTHER');
        $provider = $this->provider();

        $this->artisan('accounting:reconcile')->assertSuccessful();
        $this->assertSame([], $provider->received, 'the hourly task does not add documents to past periods');

        $this->artisan('accounting:reconcile', ['--credit-notes' => true])->assertSuccessful();
        $this->artisan('accounting:reconcile', ['--credit-notes' => true])->assertSuccessful();

        $this->assertSame(['AV-1'], $provider->received);
    }

    public function test_only_the_credit_notes_without_an_export_are_queued(): void
    {
        $invoice = $this->exportedInvoice();
        $missing = $this->creditNote($invoice, 'AV-MISSING');
        $exported = $this->creditNote($invoice, 'AV-EXPORTED');
        $export = ['provider' => 'pennylane', 'status' => AccountingExport::STATUS_COMPLETED];
        AccountingExport::create($export + ['exportable_type' => CreditNote::class, 'exportable_id' => $exported->id, 'event_type' => 'credit_note', 'idempotency_key' => str_repeat('a', 64)]);
        // An invoice that has the same id as the credit note.
        AccountingExport::create($export + ['exportable_type' => Invoice::class, 'exportable_id' => $missing->id, 'event_type' => 'invoice', 'idempotency_key' => str_repeat('b', 64)]);
        $provider = $this->provider();
        Queue::fake([ExportAccountingDocument::class]);

        $provider->enabled = false;
        $this->artisan('accounting:reconcile', ['--credit-notes' => true])->assertSuccessful();
        Queue::assertNotPushed(ExportAccountingDocument::class);

        $provider->enabled = true;
        $this->artisan('accounting:reconcile', ['--credit-notes' => true])->assertSuccessful();
        $this->assertSame(['AV-MISSING'], Queue::pushed(ExportAccountingDocument::class)->map(fn (ExportAccountingDocument $job) => $job->document->identifier())->all());
    }

    public function test_the_credit_notes_left_out_follow_the_provider_and_its_activation(): void
    {
        $invoice = $this->exportedInvoice();
        $invoice->attachMetadata('abby_income_book_id', '42');
        $this->travel(-10)->days();
        $this->creditNote($invoice, 'AV-BEFORE');
        $this->travelBack();
        $this->creditNote($invoice, 'AV-AFTER');
        $pennylane = $this->provider();
        $pennylane->activatedAt = now()->subDays(5);
        $abby = $this->provider('abby');
        $disabled = $this->provider('other');
        $disabled->enabled = false;

        $this->artisan('accounting:reconcile', ['provider' => 'pennylane', '--credit-notes' => true])->assertSuccessful();

        $this->assertSame(['AV-AFTER'], $pennylane->received);
        $this->assertSame([], $abby->received);
        $this->assertSame([], $disabled->received);

        $abby->enabled = false;
        $this->artisan('accounting:reconcile', ['--credit-notes' => true])->assertSuccessful();
        $this->assertSame([], $abby->received);

        // An export of the same credit note by one provider does not count for another.
        $abby->enabled = true;
        $this->artisan('accounting:reconcile', ['--credit-notes' => true])->assertSuccessful();
        $this->assertSame(['AV-BEFORE', 'AV-AFTER'], $abby->received);
    }

    /** Two runs at once: the second one comes while the provider receives the credit note. */
    public function test_a_document_being_exported_is_left_to_the_run_in_progress(): void
    {
        $this->freezeSecond();
        $creditNote = $this->creditNote($this->exportedInvoice(), 'AV-1');
        $provider = $this->provider();
        $second = null;
        $provider->during = function () use ($creditNote, $provider, &$second) {
            $provider->during = null;
            $second = $this->export($creditNote);
        };

        $this->export($creditNote)->assertNotReleased();

        $this->assertSame(['AV-1'], $provider->received);
        $second->assertReleased(600);
        $this->assertSame(AccountingExport::STATUS_COMPLETED, AccountingExport::sole()->status);
    }

    #[TestWith([AccountingExport::STATUS_PENDING, 10, true])]
    #[TestWith([AccountingExport::STATUS_PENDING, 9, false])]
    #[TestWith([AccountingExport::STATUS_FAILED, 10, true])]
    #[TestWith([AccountingExport::STATUS_COMPLETED, 60, false])]
    public function test_an_export_is_taken_over_once_nobody_works_on_it(string $status, int $minutes, bool $exported): void
    {
        $this->freezeSecond();
        $creditNote = $this->creditNote($this->exportedInvoice(), 'AV-1');
        $provider = $this->provider();
        $this->export($creditNote);
        AccountingExport::sole()->update(['status' => $status, 'submitted_at' => now()->subMinutes($minutes)]);
        $provider->received = [];

        $this->export($creditNote);

        $this->assertSame($exported ? ['AV-1'] : [], $provider->received);
    }

    public function test_an_export_that_failed_is_tried_again_at_once(): void
    {
        $creditNote = $this->creditNote($this->exportedInvoice(), 'AV-1');
        $provider = $this->provider();
        $provider->during = fn () => throw new \RuntimeException('Timeout');
        foreach (['first', 'second'] as $attempt) {
            try {
                $this->export($creditNote);
                $this->fail('The provider did not answer the '.$attempt.' attempt.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Timeout', $exception->getMessage());
            }
        }
        $provider->during = null;

        $this->export($creditNote);

        $this->assertSame(['AV-1', 'AV-1', 'AV-1'], $provider->received);
        $this->assertSame(AccountingExport::STATUS_COMPLETED, AccountingExport::sole()->status);
    }

    /** The team asks for it again once the document is corrected, and a double click exports it once. */
    public function test_an_export_to_review_is_tried_again_at_once_by_a_single_run(): void
    {
        $this->freezeSecond();
        $creditNote = $this->creditNote($this->exportedInvoice(), 'AV-1');
        $provider = $this->provider();
        $provider->answer = AccountingExport::STATUS_MANUAL_REVIEW;
        $this->export($creditNote);
        $provider->during = function () use ($creditNote, $provider) {
            $provider->during = null;
            $this->travel(1)->minutes();
            $this->export($creditNote)->assertReleased(600);
        };

        $this->export($creditNote);

        $this->assertSame(['AV-1', 'AV-1'], $provider->received);
    }

    private function export(CreditNote $creditNote): ExportAccountingDocument
    {
        $job = (new ExportAccountingDocument($creditNote, 'pennylane'))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle']);

        return $job;
    }
}
