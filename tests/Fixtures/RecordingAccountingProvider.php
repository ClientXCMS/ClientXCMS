<?php

namespace Tests\Fixtures;

use App\Contracts\Billing\AccountingExportProviderInterface;
use App\DTO\Billing\Accounting\AccountingExportResult;
use App\DTO\Billing\Accounting\AccountingStatusResult;
use App\DTO\Billing\Electronic\GeneratedElectronicInvoice;
use App\Models\Billing\AccountingExport;
use App\Models\Billing\CreditNote;
use App\Models\Billing\Invoice;
use App\Models\Billing\PaymentTransaction;

class RecordingAccountingProvider implements AccountingExportProviderInterface
{
    /** @var list<string> */
    public array $received = [];

    public bool $enabled = true;

    public ?\DateTimeInterface $activatedAt = null;

    /** Called while a document or a payment is being received. */
    public ?\Closure $during = null;

    public string $answer = AccountingExport::STATUS_COMPLETED;

    public function __construct(private string $name) {}

    public function key(): string
    {
        return $this->name;
    }

    public function capabilities(): array
    {
        return ['accounting', 'credit_note_import'];
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function activatedAt(): ?\DateTimeInterface
    {
        return $this->activatedAt;
    }

    public function exportDocument(Invoice|CreditNote $document, GeneratedElectronicInvoice $artifact, AccountingExport $export): AccountingExportResult
    {
        return $this->receive($document->identifier());
    }

    public function recordPayment(PaymentTransaction $transaction, GeneratedElectronicInvoice $artifact, AccountingExport $export): AccountingExportResult
    {
        return $this->receive((string) $transaction->external_id);
    }

    private function receive(string $name): AccountingExportResult
    {
        $this->received[] = $name;
        if ($this->during) {
            ($this->during)();
        }

        return new AccountingExportResult($this->answer, $name);
    }

    public function status(AccountingExport $export): AccountingStatusResult
    {
        return new AccountingStatusResult($export->status);
    }
}
