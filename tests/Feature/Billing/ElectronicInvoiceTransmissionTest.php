<?php

namespace Tests\Feature\Billing;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\Jobs\Billing\SubmitElectronicInvoice;
use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\CreditNote;
use App\Models\Billing\ElectronicDocument;
use App\Models\Billing\ElectronicDocumentEvent;
use App\Models\Billing\EReportingPeriod;
use App\Models\Billing\Invoice;
use App\Services\Billing\ElectronicProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\ChangingInvoiceRenderer;
use Tests\Fixtures\RecordingExchangeProvider;
use Tests\TestCase;

class ElectronicInvoiceTransmissionTest extends TestCase
{
    use RefreshDatabase;

    private RecordingExchangeProvider $provider;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new RecordingExchangeProvider;
        app(ElectronicProviderRegistry::class)->register($this->provider);
        $this->app->instance(ElectronicInvoiceRendererInterface::class, new ChangingInvoiceRenderer);
        Customer::factory()->create();
        $this->invoice = Invoice::factory()->create(['status' => Invoice::STATUS_PAID, 'invoice_number' => 'CTX-2026-12-0001']);
    }

    private function send(Invoice|CreditNote|null $source = null, string $provider = 'recording'): SubmitElectronicInvoice
    {
        $job = (new SubmitElectronicInvoice($source ?? $this->invoice, $provider))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle']);

        return $job;
    }

    private function sendAndFail(): void
    {
        $this->provider->answers = [new \RuntimeException('Timeout')];
        try {
            $this->send();
            $this->fail('The provider did not answer.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Timeout', $exception->getMessage());
        }
    }

    private function reconcileAnHourLater(): void
    {
        $this->travel(1)->hours();
        $this->artisan('einvoicing:reconcile')->assertSuccessful();
    }

    private function document(string $status, array $attributes = []): ElectronicDocument
    {
        return ElectronicDocument::create($attributes + [
            'documentable_type' => Invoice::class, 'documentable_id' => $this->invoice->id, 'provider' => 'recording', 'format' => 'factur-x-en16931',
            'status' => $status, 'idempotency_key' => bin2hex(random_bytes(32)), 'payload_sha256' => str_repeat('a', 64),
        ]);
    }

    public function test_an_invoice_accepted_after_a_failure_is_not_sent_again(): void
    {
        $this->sendAndFail();
        $failed = ElectronicDocument::sole();
        $this->assertSame([ElectronicDocument::STATUS_FAILED, 'Timeout'], [$failed->status, $failed->last_error_message]);

        for ($pass = 0; $pass < 3; $pass++) {
            $this->reconcileAnHourLater();
        }

        $this->assertCount(2, $this->provider->received, 'the failed attempt and the accepted one');
        $document = ElectronicDocument::sole();
        $this->assertTrue($document->is($failed));
        $this->assertSame([ElectronicDocument::STATUS_SUBMITTED, 'recording-2', null], [$document->status, $document->provider_document_id, $document->last_error_message]);
        $this->assertCount(1, array_unique(array_column($this->provider->received, 'key')), 'the provider recognizes the invoice by its key');
        $this->assertNotSame($failed->payload_sha256, $document->payload_sha256, 'the document describes the file that was accepted');
    }

    public function test_an_accepted_invoice_is_not_sent_again_whatever_the_provider_calls_its_status(): void
    {
        foreach ([ElectronicDocument::STATUS_DELIVERED, ElectronicDocument::STATUS_SUBMITTED, 'received'] as $index => $status) {
            $invoice = Invoice::factory()->create(['invoice_number' => 'CTX-2026-12-001'.$index]);
            $this->provider->answers = [$status];
            $this->send($invoice);
            $this->send($invoice);
            $this->assertSame($status, $invoice->electronicDocuments()->sole()->status);
        }

        $this->assertCount(3, $this->provider->received);
    }

    public function test_an_invoice_with_several_failed_documents_is_sent_once_and_only_if_none_was_accepted(): void
    {
        $this->document(ElectronicDocument::STATUS_FAILED);
        $newest = $this->document(ElectronicDocument::STATUS_FAILED);
        $this->reconcileAnHourLater();
        $this->reconcileAnHourLater();

        $this->assertSame([$newest->idempotency_key], array_column($this->provider->received, 'key'));

        $accepted = Invoice::factory()->create(['invoice_number' => 'CTX-2026-12-0002']);
        $this->document(ElectronicDocument::STATUS_DELIVERED, ['documentable_id' => $accepted->id, 'provider_document_id' => 'known']);
        $this->document(ElectronicDocument::STATUS_FAILED, ['documentable_id' => $accepted->id]);
        $this->reconcileAnHourLater();
        $this->send($accepted);

        $this->assertCount(1, $this->provider->received);
    }

    public function test_the_hourly_task_only_queues_the_invoices_left_to_send(): void
    {
        Queue::fake([SubmitElectronicInvoice::class]);
        $this->document(ElectronicDocument::STATUS_DELIVERED, ['provider_document_id' => 'known']);
        $this->document(ElectronicDocument::STATUS_FAILED);
        $first = Invoice::factory()->create(['invoice_number' => 'CTX-2026-12-0002']);
        $this->document(ElectronicDocument::STATUS_FAILED, ['documentable_id' => $first->id]);
        // Neither another provider nor a credit note that has the same id says anything about this invoice.
        $this->document(ElectronicDocument::STATUS_DELIVERED, ['documentable_id' => $first->id, 'provider' => 'other', 'provider_document_id' => 'known']);
        CreditNote::forceCreate(['id' => $first->id, 'credit_note_number' => 'CTX-AVOIR-2026-12-0001', 'invoice_id' => $first->id, 'customer_id' => $first->customer_id, 'amount' => 10, 'tax' => 2, 'currency' => 'EUR']);
        $this->document(ElectronicDocument::STATUS_DELIVERED, ['documentable_type' => CreditNote::class, 'documentable_id' => $first->id, 'provider_document_id' => 'credit-note']);
        $second = Invoice::factory()->create(['invoice_number' => 'CTX-2026-12-0003']);
        $this->document(ElectronicDocument::STATUS_FAILED, ['documentable_id' => $second->id]);

        $this->reconcileAnHourLater();

        $queued = Queue::pushed(SubmitElectronicInvoice::class)->map(fn (SubmitElectronicInvoice $job) => $job->source->identifier().' '.$job->providerKey);
        $this->assertSame(['CTX-2026-12-0002 recording', 'CTX-2026-12-0003 recording'], $queued->all());
    }

    public function test_a_new_attempt_forgets_the_reference_of_the_previous_one(): void
    {
        $document = $this->document(ElectronicDocument::STATUS_FAILED, ['provider_document_id' => 'previous']);

        $this->sendAndFail();

        $this->assertNull($document->fresh()->provider_document_id, 'an attempt that stops does not pass for an accepted one');
    }

    public function test_an_invoice_being_sent_is_left_to_the_attempt_in_progress(): void
    {
        $this->freezeSecond();
        $document = $this->document(ElectronicDocument::STATUS_SUBMITTED, ['submitted_at' => now()]);

        $this->travel(9)->minutes();
        $this->send()->assertReleased(600);
        $this->assertSame([], $this->provider->received);

        $this->travel(2)->minutes();
        $this->send()->assertNotReleased();
        $this->assertSame([$document->idempotency_key], array_column($this->provider->received, 'key'), 'an attempt that stopped without an answer is taken over');
    }

    public function test_the_hourly_task_takes_over_an_attempt_that_stopped_without_an_answer(): void
    {
        $this->freezeSecond();
        $document = $this->document(ElectronicDocument::STATUS_SUBMITTED, ['submitted_at' => now()]);

        $this->travel(9)->minutes();
        $this->artisan('einvoicing:reconcile')->assertSuccessful();
        $this->assertSame([], $this->provider->received, 'the attempt can still be in progress');

        for ($pass = 0; $pass < 3; $pass++) {
            $this->reconcileAnHourLater();
        }

        $this->assertSame([$document->idempotency_key], array_column($this->provider->received, 'key'), 'sent once, under the key the provider may know');
        $this->assertSame('recording-1', $document->fresh()->provider_document_id);
    }

    public function test_only_an_attempt_without_an_answer_for_ten_minutes_has_stopped(): void
    {
        $this->freezeSecond();
        $stopped = $this->document(ElectronicDocument::STATUS_SUBMITTED, ['submitted_at' => now()->subMinutes(10)]);
        $this->document(ElectronicDocument::STATUS_SUBMITTED, ['submitted_at' => now()->subSeconds(599)]);
        $this->document(ElectronicDocument::STATUS_SUBMITTED, ['submitted_at' => now()->subDay(), 'provider_document_id' => 'answered']);
        $this->document(ElectronicDocument::STATUS_REJECTED, ['submitted_at' => now()->subDay()]);

        $this->assertSame([$stopped->id], ElectronicDocument::interrupted()->pluck('id')->all());
    }

    public function test_the_invoice_is_locked_before_its_documents_are_read(): void
    {
        $steps = [];
        DB::listen(function ($query) use (&$steps) {
            if (str_contains($query->sql, 'from `invoices`') && str_contains($query->sql, 'for update')) {
                $steps[] = 'lock';
            } elseif (str_contains($query->sql, 'from `electronic_documents`')) {
                $steps[] = 'read';
            } elseif (str_contains($query->sql, 'insert into `electronic_documents`')) {
                $steps[] = 'write';
            }
        });

        $this->send();

        $this->assertSame('lock', $steps[0] ?? null, 'two jobs at once cannot both send the invoice');
        $this->assertSame(1, count(array_keys($steps, 'write')));
    }

    public function test_a_rejected_invoice_is_only_sent_again_on_request_and_under_a_new_key(): void
    {
        $this->document(ElectronicDocument::STATUS_FAILED);
        $rejected = $this->document(ElectronicDocument::STATUS_REJECTED, ['provider_document_id' => 'recording-1']);
        $this->reconcileAnHourLater();
        $this->assertSame([], $this->provider->received);

        $this->send();

        $this->assertCount(1, $this->provider->received);
        $this->assertNotSame($rejected->idempotency_key, $this->provider->received[0]['key']);
        $document = $rejected->fresh();
        $this->assertSame([ElectronicDocument::STATUS_SUBMITTED, 'recording-1', $this->provider->received[0]['key']], [$document->status, $document->provider_document_id, $document->idempotency_key], 'a provider can keep its reference');
    }

    public function test_the_history_keeps_every_attempt_that_failed(): void
    {
        $this->freezeSecond();
        foreach (['First', 'Second', 'Second'] as $message) {
            $this->provider->answers = [new \RuntimeException($message)];
            try {
                $this->send();
            } catch (\RuntimeException) {
            }
        }

        $this->assertSame(['First', 'Second', 'Second'], ElectronicDocumentEvent::where('event_code', 'failed')->orderBy('id')->get()->pluck('payload.error')->all());
        $this->assertSame(1, ElectronicDocumentEvent::where('event_code', 'submitted')->count());
    }

    private function retry(ElectronicDocument $document, array $permissions = [Permission::MANAGE_SETTINGS]): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.electronic-invoicing.retry', ['document', $document]), [], $permissions);
    }

    #[DataProvider('statuses_held_by_the_provider')]
    public function test_an_invoice_held_by_the_provider_is_not_sent_again_on_request(string $status): void
    {
        $document = $this->document($status, ['provider_document_id' => 'held', 'submitted_at' => now()]);
        $this->assertFalse($document->isBeingSent());

        $this->retry($document)->assertSessionHas('info', __('einvoicing.admin.dashboard.retry_held'))->assertSessionMissing('success');

        $this->assertSame([], $this->provider->received);
        $this->assertSame('held', $document->fresh()->provider_document_id);
    }

    public static function statuses_held_by_the_provider(): array
    {
        return [['pending'], ['submitted'], ['delivered'], ['received'], ['accepted'], ['approved'], ['processing'], ['sent'], ['not_delivered']];
    }

    #[DataProvider('statuses_to_send_again')]
    public function test_any_other_answer_waits_for_the_team_to_send_the_invoice_again(string $status): void
    {
        $document = $this->document($status, ['provider_document_id' => 'turned-down', 'submitted_at' => now()]);
        $this->reconcileAnHourLater();
        $this->send();
        $this->assertSame([], $this->provider->received, 'nothing leaves without a request');

        $this->retry($document)->assertSessionHas('success', __('einvoicing.admin.dashboard.retry_planned'));

        $this->assertCount(1, $this->provider->received);
        $this->assertNotSame($document->idempotency_key, $this->provider->received[0]['key'], 'the provider takes it for a new request');
    }

    public static function statuses_to_send_again(): array
    {
        return [['refused'], ['declined'], ['submission_failed'], ['error']];
    }

    #[TestWith(['pending'])]
    #[TestWith(['submitted'])]
    #[TestWith(['processing'])]
    #[TestWith(['sent'])]
    public function test_the_hourly_task_asks_what_became_of_an_invoice_still_in_progress(string $status): void
    {
        $document = $this->document($status, ['provider_document_id' => 'held', 'submitted_at' => now()]);

        $this->reconcileAnHourLater();
        $this->assertSame(['held'], $this->provider->asked);
        $this->assertSame($status, $document->fresh()->status);

        $this->provider->status = 'declined';
        $this->reconcileAnHourLater();
        $this->reconcileAnHourLater();
        $this->assertSame(['held', 'held'], $this->provider->asked, 'an answer that ends the invoice is not asked again');
        $this->assertSame('declined', $document->fresh()->status);
        $this->assertSame([], $this->provider->received, 'nothing leaves without a request');

        $this->retry($document)->assertSessionHas('success', __('einvoicing.admin.dashboard.retry_planned'));
        $this->assertCount(1, $this->provider->received);
    }

    #[TestWith(['delivered'])]
    #[TestWith(['accepted'])]
    #[TestWith(['rejected'])]
    #[TestWith(['refused'])]
    public function test_the_hourly_task_does_not_ask_about_an_invoice_that_is_settled(string $status): void
    {
        $this->document($status, ['provider_document_id' => 'settled', 'submitted_at' => now()]);

        $this->reconcileAnHourLater();

        $this->assertSame([], $this->provider->asked);
    }

    public function test_an_invoice_requested_twice_is_sent_once(): void
    {
        $this->document('refused', ['provider_document_id' => 'turned-down']);
        $document = $this->document('declined', ['provider_document_id' => 'turned-down-again']);
        $this->provider->answers = ['queued'];
        Queue::fake();
        $this->retry($document);
        $this->retry($document);

        $jobs = Queue::pushed(SubmitElectronicInvoice::class);
        $this->assertCount(2, $jobs);
        $jobs->each(fn (SubmitElectronicInvoice $job) => $this->app->call([$job, 'handle']));

        $this->assertCount(1, $this->provider->received);
    }

    public function test_an_invoice_accepted_since_the_request_is_not_sent(): void
    {
        $document = $this->document('refused', ['provider_document_id' => 'turned-down']);
        Queue::fake();
        $this->retry($document);
        $document->update(['status' => ElectronicDocument::STATUS_DELIVERED]);

        $this->app->call([Queue::pushed(SubmitElectronicInvoice::class)->sole(), 'handle']);

        $this->assertSame([], $this->provider->received);
    }

    public function test_the_team_reads_that_the_invoice_is_being_sent(): void
    {
        $this->document(ElectronicDocument::STATUS_FAILED);
        $document = $this->document(ElectronicDocument::STATUS_SUBMITTED, ['submitted_at' => now()->subMinutes(5)]);
        $this->retry($document)->assertSessionHas('info', __('einvoicing.admin.dashboard.retry_in_progress'))->assertSessionMissing('success');
        $this->assertSame([], $this->provider->received);

        $this->travel(6)->minutes();
        $this->retry($document)->assertSessionHas('success', __('einvoicing.admin.dashboard.retry_planned'));
        $this->assertCount(1, $this->provider->received);
    }

    public function test_the_answer_is_about_the_invoice_whichever_of_its_documents_is_chosen(): void
    {
        $failed = $this->document(ElectronicDocument::STATUS_FAILED);
        $this->document(ElectronicDocument::STATUS_DELIVERED, ['provider_document_id' => 'other', 'provider' => 'other']);
        $this->retry($failed)->assertSessionHas('success');
        $this->assertCount(1, $this->provider->received);

        $failed = $this->document(ElectronicDocument::STATUS_FAILED);
        $this->retry($failed)->assertSessionHas('info', __('einvoicing.admin.dashboard.retry_held'));
        $this->assertCount(1, $this->provider->received);
    }

    public function test_the_permission_is_required_to_send_an_invoice_again(): void
    {
        $this->retry($this->document(ElectronicDocument::STATUS_FAILED), [Permission::MANAGE_INVOICES])->assertForbidden();

        $this->assertSame([], $this->provider->received);
    }

    public function test_each_provider_receives_the_invoice(): void
    {
        $other = new RecordingExchangeProvider('other');
        app(ElectronicProviderRegistry::class)->register($other);

        $this->send();
        $this->send(provider: 'other');

        $this->assertCount(1, $this->provider->received);
        $this->assertCount(1, $other->received);
    }

    public function test_an_accepted_invoice_stays_accepted_when_its_history_cannot_be_written(): void
    {
        ElectronicDocumentEvent::creating(function (ElectronicDocumentEvent $event) {
            if ($event->event_code === ElectronicDocument::STATUS_DELIVERED) {
                throw new \RuntimeException('History');
            }
        });
        $this->provider->answers = [ElectronicDocument::STATUS_DELIVERED];

        try {
            $this->send();
        } catch (\RuntimeException $exception) {
            $this->assertSame('History', $exception->getMessage());
        }
        $this->reconcileAnHourLater();
        $this->send();

        $this->assertCount(1, $this->provider->received);
        $this->assertSame(ElectronicDocument::STATUS_DELIVERED, ElectronicDocument::sole()->status);
    }

    public function test_the_hourly_task_goes_past_a_failed_report_and_a_deleted_credit_note(): void
    {
        $creditNote = CreditNote::create(['credit_note_number' => 'CTX-AVOIR-2026-12-0001', 'invoice_id' => $this->invoice->id, 'customer_id' => $this->invoice->customer_id, 'amount' => 10, 'tax' => 2, 'currency' => 'EUR']);
        $creditNote->delete();
        $this->document(ElectronicDocument::STATUS_FAILED, ['documentable_type' => CreditNote::class, 'documentable_id' => $creditNote->id]);
        $period = EReportingPeriod::create(['type' => EReportingPeriod::TYPE_PAYMENT, 'regime' => 'real_normal_monthly', 'provider' => 'recording', 'period_start' => now()->startOfMonth(), 'period_end' => now()->endOfMonth(), 'due_at' => now()->addYear(), 'status' => 'failed', 'idempotency_key' => str_repeat('b', 64)]);
        $this->document(ElectronicDocument::STATUS_FAILED, ['documentable_type' => EReportingPeriod::class, 'documentable_id' => $period->id]);
        $this->document(ElectronicDocument::STATUS_FAILED);

        $this->reconcileAnHourLater();

        $this->assertSame(['CTX-2026-12-0001'], array_column($this->provider->received, 'source'));
    }

    /** On the default queue the answer of the provider comes back to the task itself. */
    public function test_the_hourly_task_tries_every_invoice_and_report_when_the_first_ones_are_refused(): void
    {
        config(['queue.default' => 'sync']);
        $this->document(ElectronicDocument::STATUS_FAILED);
        foreach ([ElectronicDocument::STATUS_FAILED, ElectronicDocument::STATUS_SUBMITTED] as $index => $status) {
            $invoice = Invoice::factory()->create(['invoice_number' => 'CTX-2026-12-001'.$index]);
            $this->document($status, ['documentable_id' => $invoice->id, 'submitted_at' => now()]);
        }
        foreach ([EReportingPeriod::TYPE_PAYMENT, EReportingPeriod::TYPE_TRANSACTION] as $type) {
            EReportingPeriod::create(['type' => $type, 'regime' => 'real_normal_monthly', 'provider' => 'recording', 'period_start' => now()->startOfMonth(), 'period_end' => now()->endOfMonth(), 'due_at' => now(), 'status' => 'failed', 'idempotency_key' => hash('sha256', $type)]);
        }
        $this->provider->answers = [new \RuntimeException('Refused'), ElectronicDocument::STATUS_DELIVERED, ElectronicDocument::STATUS_DELIVERED, new \RuntimeException('Refused')];
        Exceptions::fake();

        foreach ([1, 2] as $pass) {
            $this->travel(1)->hours();
            $this->artisan('einvoicing:reconcile')->assertFailed();
        }

        $this->assertSame(['CTX-2026-12-0001', 'CTX-2026-12-0010', 'CTX-2026-12-0011', 'CTX-2026-12-0001'], array_column($this->provider->received, 'source'));
        $this->assertSame(0, EReportingPeriod::whereNull('last_error')->count(), 'each report was tried');
        Exceptions::assertReportedCount(6);
    }
}
