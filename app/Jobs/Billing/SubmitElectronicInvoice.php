<?php

namespace App\Jobs\Billing;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\DTO\Billing\Electronic\GeneratedElectronicInvoice;
use App\Models\Billing\CreditNote;
use App\Models\Billing\ElectronicDocument;
use App\Models\Billing\ElectronicDocumentEvent;
use App\Models\Billing\Invoice;
use App\Services\Billing\ElectronicProviderRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class SubmitElectronicInvoice implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Longer than any call to a provider: past it, an attempt without an answer has stopped. */
    private const ATTEMPT_SECONDS = 600;

    public int $tries = 4;

    public array $backoff = [300, 900, 3600];

    public function __construct(public Invoice|CreditNote $source, public ?string $providerKey = null)
    {
        $this->afterCommit();
    }

    public function handle(ElectronicInvoiceRendererInterface $renderer, ElectronicProviderRegistry $registry): void
    {
        $provider = $registry->get($this->providerKey);
        $artifact = $renderer->render($this->source);
        $document = $this->startAttempt($provider->key(), $artifact);
        if ($document === null) {
            return;
        }
        try {
            $this->event($document, 'generated', ElectronicDocument::STATUS_PENDING, ['manifest' => $artifact->manifest]);
            $this->event($document, 'submitted', ElectronicDocument::STATUS_SUBMITTED, ['provider' => $provider->key()]);
            $result = $provider->submitInvoice($document, $artifact);
        } catch (\Throwable $exception) {
            $document->update(['status' => ElectronicDocument::STATUS_FAILED, 'last_error_code' => class_basename($exception), 'last_error_message' => $exception->getMessage()]);
            $this->event($document, 'failed', ElectronicDocument::STATUS_FAILED, ['error' => $exception->getMessage()]);
            throw $exception;
        }
        $document->update(['provider_document_id' => $result->externalId, 'status' => $result->status, 'structured_document_path' => $result->artifactPath, 'submitted_at' => now(), 'delivered_at' => $result->status === ElectronicDocument::STATUS_DELIVERED ? now() : null, 'raw_response' => $result->response, 'last_error_code' => null, 'last_error_message' => null]);
        $this->event($document, $result->status, $result->status, $result->response);
    }

    /** The document to send now, or null when the provider has the invoice already or another attempt is in progress. */
    private function startAttempt(string $provider, GeneratedElectronicInvoice $artifact): ?ElectronicDocument
    {
        return DB::transaction(function () use ($provider, $artifact) {
            // Locked: two jobs at once would both see that nothing was sent.
            $this->source->newQueryWithoutScopes()->whereKey($this->source->getKey())->lockForUpdate()->first();
            $documents = $this->source->electronicDocuments()->where('provider', $provider);
            if ((clone $documents)->accepted()->exists()) {
                return null;
            }
            $document = $documents->latest('id')->first() ?? $this->source->electronicDocuments()->make(['provider' => $provider, 'format' => 'factur-x-en16931']);
            if ($document->status === ElectronicDocument::STATUS_SUBMITTED && $document->submitted_at?->gt(now()->subSeconds(self::ATTEMPT_SECONDS))) {
                $this->release(self::ATTEMPT_SECONDS);

                return null;
            }
            // The key only changes after a refusal: otherwise the provider recognizes an invoice it received without answering.
            if (! $document->exists || $document->status === ElectronicDocument::STATUS_REJECTED) {
                $document->idempotency_key = ElectronicDocument::idempotencyKey($this->source, $provider, $artifact->sha256);
            }
            $document->fill(['status' => ElectronicDocument::STATUS_SUBMITTED, 'submitted_at' => now(), 'payload_sha256' => $artifact->sha256, 'provider_document_id' => null])->save();

            return $document;
        });
    }

    private function event(ElectronicDocument $document, string $code, string $status, array $payload): void
    {
        ElectronicDocumentEvent::firstOrCreate(['electronic_document_id' => $document->id, 'provider_event_id' => hash('sha256', $document->idempotency_key.'|'.$code)], ['provider_status' => $status, 'internal_status' => $status, 'event_code' => $code, 'payload' => $payload, 'occurred_at' => now(), 'received_at' => now()]);
    }
}
