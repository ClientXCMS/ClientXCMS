<?php

namespace Tests\Feature\Billing;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\Jobs\Billing\SubmitElectronicInvoice;
use App\Models\Account\Customer;
use App\Models\Billing\CreditNote;
use App\Models\Billing\ElectronicDocument;
use App\Models\Billing\ElectronicDocumentEvent;
use App\Models\Billing\EReportingPeriod;
use App\Models\Billing\Invoice;
use App\Services\Billing\ElectronicProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
}
