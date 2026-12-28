<?php

namespace Tests\Fixtures;

use App\Core\Domain\FakeDomainRegistrar;
use App\DTO\Domain\DomainInfoDTO;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;
use Carbon\Carbon;

// A registrar that keeps its own end date, apart from the dates of the service.
class DatedDomainRegistrar extends FakeDomainRegistrar
{
    public ?Carbon $end = null;

    public ?Carbon $createdAt = null;

    public string $status = 'ACT';

    public ?string $refusal = null;

    public ?\Throwable $readingFailure = null;

    /** The date given does not follow the orders. */
    public bool $frozen = false;

    /** @var list<int> */
    public array $years = [];

    public int $readings = 0;

    /** Answers with the end date of the service. */
    public bool $repeatsService = false;

    /** Answers with the end date kept in the data of the service. */
    public bool $repeatsData = false;

    public function renew(Service $service, int $years): ServiceStateChangeDTO
    {
        $this->years[] = $years;
        if ($this->refusal !== null) {
            return new ServiceStateChangeDTO($service, false, $this->refusal);
        }
        if (! $this->frozen) {
            $this->end = $this->end?->copy()->addYears($years);
        }
        if ($this->end !== null) {
            $this->store($service, []);
        }

        return new ServiceStateChangeDTO($service, true, 'Domain renewed');
    }

    public function getDomain(Service $service): DomainInfoDTO
    {
        $this->readings++;
        $end = match (true) {
            $this->repeatsService => $service->expires_at,
            $this->repeatsData => Carbon::make($service->data['expires_at'] ?? null),
            default => $this->end?->copy(),
        };
        $this->store($service, ['registrar_id' => 'read-at-the-registrar']);
        if ($this->readingFailure !== null) {
            throw $this->readingFailure;
        }

        return new DomainInfoDTO('example.com', $this->status, $this->createdAt, $end);
    }

    private function store(Service $service, array $data): void
    {
        $service->data = array_merge($service->data ?? [], $data, ['expires_at' => $this->end?->toDateString()]);
        $service->save();
    }
}
