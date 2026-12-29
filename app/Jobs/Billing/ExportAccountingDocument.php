<?php

namespace App\Jobs\Billing;

use App\Contracts\Billing\ElectronicInvoiceRendererInterface;
use App\Models\Billing\AccountingExport;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Services\Billing\AccountingProviderRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExportAccountingDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** The metadata that the extension of each provider writes on an invoice it has exported. */
    public const INVOICE_REFERENCES = ['abby' => 'abby_income_book_id', 'pennylane' => 'pennylane_invoice_id'];

    public int $tries = 4;

    public array $backoff = [300, 900, 3600];

    public function __construct(public Invoice|CreditNote $document, public string $providerKey)
    {
        $this->afterCommit();
    }

    public function handle(AccountingProviderRegistry $registry, ElectronicInvoiceRendererInterface $renderer): void
    {
        $provider = $registry->get($this->providerKey);
        if (! $provider->enabled() || ($provider->activatedAt() && $this->document->created_at->lt($provider->activatedAt()))) {
            return;
        }
        $invoice = $this->document instanceof CreditNote ? $this->document->invoice : $this->document;
        $reference = self::INVOICE_REFERENCES[$provider->key()] ?? null;
        // The reference is the one of the invoice: its credit notes are documents of their own.
        if ($reference && $this->document instanceof Invoice && $invoice->hasMetadata($reference)) {
            // A run can stop between the answer of the provider and the end of its export.
            AccountingExport::whereMorphedTo('exportable', $invoice)->where('provider', $provider->key())->whereIn('status', [AccountingExport::STATUS_PENDING, AccountingExport::STATUS_FAILED])
                ->update(['status' => AccountingExport::STATUS_COMPLETED, 'external_id' => $invoice->getMetadata($reference), 'completed_at' => now()]);

            return;
        }
        $event = $this->document instanceof CreditNote ? 'credit_note' : 'invoice';
        $fingerprint = hash('sha256', json_encode([$provider->key(), $event, $this->document::class, $this->document->getKey(), $this->document->identifier(), $invoice->billing_snapshot], JSON_THROW_ON_ERROR));
        $export = AccountingExport::firstOrCreate(['idempotency_key' => $fingerprint], ['exportable_type' => $this->document::class, 'exportable_id' => $this->document->getKey(), 'provider' => $provider->key(), 'event_type' => $event, 'status' => AccountingExport::STATUS_PENDING]);
        if ($export->isSettled()) {
            return;
        }
        if (in_array('defer_invoice_until_payment', $provider->capabilities(), true) && $this->document instanceof Invoice) {
            $export->update(['status' => AccountingExport::STATUS_WAITING_PAYMENT]);

            return;
        }
        if (! $export->startAttempt()) {
            $this->release(AccountingExport::ATTEMPT_SECONDS);

            return;
        }
        try {
            $artifact = $renderer->render($this->document);
            $export->answered($provider->exportDocument($this->document, $artifact, $export), $artifact->sha256);
        } catch (\Throwable $exception) {
            $export->failed($exception);
            throw $exception;
        }
    }
}
