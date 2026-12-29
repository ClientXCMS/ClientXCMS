<?php

namespace App\Console\Commands\Billing;

use App\Jobs\Billing\SubmitElectronicInvoice;
use App\Jobs\Billing\SubmitEReportingPeriod;
use App\Models\Billing\CreditNote;
use App\Models\Billing\ElectronicDocument;
use App\Models\Billing\ElectronicDocumentEvent;
use App\Models\Billing\EReportingPeriod;
use App\Models\Billing\Invoice;
use App\Services\Billing\ElectronicProviderRegistry;
use Illuminate\Console\Command;

class ReconcileElectronicInvoicing extends Command
{
    protected $signature = 'einvoicing:reconcile';

    protected $description = 'Réconcilie les statuts et relance les transmissions électroniques échouées.';

    private bool $successful = true;

    public function handle(ElectronicProviderRegistry $registry): int
    {
        ElectronicDocument::with('documentable')->whereIn('status', [ElectronicDocument::STATUS_PENDING, ElectronicDocument::STATUS_SUBMITTED])->where('provider', '!=', 'manual')->chunkById(100, function ($documents) use ($registry) {
            foreach ($documents as $document) {
                try {
                    $result = $registry->get($document->provider)->fetchStatus($document);
                    $document->update(['status' => $result->status, 'delivered_at' => $result->status === ElectronicDocument::STATUS_DELIVERED ? now() : $document->delivered_at, 'raw_response' => $result->response]);
                    ElectronicDocumentEvent::firstOrCreate(['electronic_document_id' => $document->id, 'provider_event_id' => hash('sha256', $document->idempotency_key.'|reconcile|'.$result->status)], ['provider_status' => $result->status, 'internal_status' => $result->status, 'event_code' => 'reconciled', 'payload' => $result->response, 'occurred_at' => now(), 'received_at' => now()]);
                } catch (\Throwable $exception) {
                    $document->update(['last_error_code' => class_basename($exception), 'last_error_message' => $exception->getMessage()]);
                }
            }
        });
        ElectronicDocument::with('documentable')->whereHasMorph('documentable', [Invoice::class, CreditNote::class])
            ->where('provider', '!=', 'manual')
            ->where(fn ($query) => $query->where(fn ($query) => $query->where('status', ElectronicDocument::STATUS_FAILED)->where('updated_at', '<=', now()->subMinutes(5)))->orWhere(fn ($query) => $query->interrupted()))
            // Only the last attempt of an invoice counts, and none does once the provider has accepted one.
            ->whereNotExists(ElectronicDocument::from('electronic_documents as others')
                ->whereColumn('others.documentable_type', 'electronic_documents.documentable_type')
                ->whereColumn('others.documentable_id', 'electronic_documents.documentable_id')
                ->whereColumn('others.provider', 'electronic_documents.provider')
                ->where(fn ($query) => $query->whereColumn('others.id', '>', 'electronic_documents.id')->orWhere(fn ($query) => $query->accepted())))
            ->each(fn ($document) => $this->attempt(fn () => SubmitElectronicInvoice::dispatch($document->documentable, $document->provider)));
        EReportingPeriod::where('status', 'failed')->where('due_at', '<=', now())->each(fn ($period) => $this->attempt(fn () => SubmitEReportingPeriod::dispatch($period)));

        return $this->successful ? self::SUCCESS : self::FAILURE;
    }

    // On the sync queue, a refusal of the provider comes back here: it is reported, and never keeps the next ones from being sent.
    private function attempt(\Closure $dispatch): void
    {
        try {
            $dispatch();
        } catch (\Throwable $exception) {
            $this->successful = false;
            report($exception);
        }
    }
}
