<?php

namespace App\Console\Commands\Billing;

use App\Jobs\Billing\ExportAccountingDocument;
use App\Jobs\Billing\ExportAccountingPayment;
use App\Models\Billing\AccountingExport;
use App\Models\Billing\CreditNote;
use App\Models\Billing\PaymentTransaction;
use App\Services\Billing\AccountingProviderRegistry;
use Illuminate\Console\Command;

class ReconcileAccountingExports extends Command
{
    protected $signature = 'accounting:reconcile {provider?}
                            {--credit-notes : Exporte aussi les avoirs restés sans export alors que leur facture en a un}';

    protected $description = 'Réconcilie et relance les exports comptables créés après activation.';

    public function handle(AccountingProviderRegistry $registry): int
    {
        $query = AccountingExport::with('exportable')->where(fn ($query) => $query->whereIn('status', [AccountingExport::STATUS_SUBMITTED, AccountingExport::STATUS_FAILED])->orWhere(fn ($query) => $query->interrupted()));
        if ($this->argument('provider')) {
            $query->where('provider', $this->argument('provider'));
        }
        $query->chunkById(100, function ($exports) use ($registry) {
            foreach ($exports as $export) {
                try {
                    if ($export->status === AccountingExport::STATUS_SUBMITTED) {
                        $result = $registry->get($export->provider)->status($export);
                        $export->update(['status' => $result->status, 'response' => $result->response, 'completed_at' => $result->status === AccountingExport::STATUS_COMPLETED ? now() : null]);
                    } elseif ($export->exportable instanceof PaymentTransaction) {
                        ExportAccountingPayment::dispatch($export->exportable, $export->provider);
                    } else {
                        ExportAccountingDocument::dispatch($export->exportable, $export->provider);
                    }
                } catch (\Throwable $exception) {
                    $export->update(['last_error_code' => class_basename($exception), 'last_error_message' => $exception->getMessage()]);
                }
            }
        });
        if ($this->option('credit-notes')) {
            $this->exportMissingCreditNotes($registry);
        }

        return self::SUCCESS;
    }

    private function exportMissingCreditNotes(AccountingProviderRegistry $registry): void
    {
        foreach (array_intersect_key(ExportAccountingDocument::INVOICE_REFERENCES, $registry->enabled()) as $provider => $reference) {
            if ($this->argument('provider') && $this->argument('provider') !== $provider) {
                continue;
            }
            CreditNote::whereHas('invoice.metadata', fn ($metadata) => $metadata->where('key', $reference))
                ->whereNotExists(AccountingExport::whereColumn('exportable_id', 'credit_notes.id')->where('exportable_type', CreditNote::class)->where('provider', $provider))
                ->chunkById(100, fn ($creditNotes) => $creditNotes->each(fn (CreditNote $creditNote) => ExportAccountingDocument::dispatch($creditNote, $provider)));
        }
    }
}
