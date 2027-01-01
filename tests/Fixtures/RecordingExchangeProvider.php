<?php

namespace Tests\Fixtures;

use App\Contracts\Billing\ElectronicExchangeProviderInterface;
use App\DTO\Billing\Electronic\GeneratedElectronicInvoice;
use App\DTO\Billing\Electronic\PaymentReportPayload;
use App\DTO\Billing\Electronic\ProviderStatusResult;
use App\DTO\Billing\Electronic\ProviderSubmissionResult;
use App\DTO\Billing\Electronic\TransactionReportPayload;
use App\Models\Billing\ElectronicDocument;
use App\Models\Billing\EReportingPeriod;

class RecordingExchangeProvider implements ElectronicExchangeProviderInterface
{
    /** @var list<array{source: string, key: string}> */
    public array $received = [];

    /** @var list<\Throwable|string> The next answers, a status or an error: accepted once the list is empty. */
    public array $answers = [];

    /** @var list<string|null> The references of the documents whose status was asked. */
    public array $asked = [];

    /** The status given when it is asked: the one already known when null. */
    public ?string $status = null;

    public function __construct(private string $name = 'recording') {}

    public function key(): string
    {
        return $this->name;
    }

    public function capabilities(): array
    {
        return ['einvoicing', 'b2b'];
    }

    public function submitInvoice(ElectronicDocument $document, GeneratedElectronicInvoice $artifact): ProviderSubmissionResult
    {
        $this->received[] = ['source' => $document->documentable->identifier(), 'key' => $document->idempotency_key];
        $answer = array_shift($this->answers) ?? ElectronicDocument::STATUS_SUBMITTED;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return new ProviderSubmissionResult($this->name.'-'.count($this->received), $answer);
    }

    public function submitTransactionReport(EReportingPeriod $period, TransactionReportPayload $payload): ProviderSubmissionResult
    {
        throw new \LogicException('Not used.');
    }

    public function submitPaymentReport(EReportingPeriod $period, PaymentReportPayload $payload): ProviderSubmissionResult
    {
        throw new \LogicException('Not used.');
    }

    public function fetchStatus(ElectronicDocument $document): ProviderStatusResult
    {
        $this->asked[] = $document->provider_document_id;

        return new ProviderStatusResult($this->status ?? $document->status);
    }
}
