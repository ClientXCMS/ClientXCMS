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

    /** Grants the next renewals, but its answer is lost. */
    public bool $losesAnswers = false;

    public ?\Throwable $readingFailure = null;

    /** The date given does not follow the orders. */
    public bool $frozen = false;

    /** @var list<int> */
    public array $years = [];

    public int $readings = 0;

    /** Called once, while the next answer is on its way. */
    public ?\Closure $whileReading = null;

    /** Recognises a renewal it has already been asked for by the counter of the service, until it has confirmed it. */
    public bool $remembersAttempts = false;

    /** @var array{renewals: int, end: ?string}|null */
    private ?array $attempt = null;

    /** Answers with the end date of the service. */
    public bool $repeatsService = false;

    /** Answers with the end date kept in the data of the service. */
    public bool $repeatsData = false;

    public function renew(Service $service, int $years): ServiceStateChangeDTO
    {
        if ($this->remembersAttempts) {
            $attempt = ['renewals' => $service->renewals, 'end' => $this->end?->toDateString()];
            if ($this->attempt !== null && $this->attempt['renewals'] === $attempt['renewals'] && $attempt['end'] > $this->attempt['end']) {
                $this->attempt = null;

                return new ServiceStateChangeDTO($service, true, 'Domain already renewed');
            }
            $this->attempt = $attempt;
        }
        $this->years[] = $years;
        if ($this->refusal !== null) {
            return new ServiceStateChangeDTO($service, false, $this->refusal);
        }
        $this->attempt = null;
        if (! $this->frozen) {
            $this->end = $this->end?->copy()->addYears($years);
        }
        if ($this->losesAnswers) {
            return new ServiceStateChangeDTO($service, false, 'Timed out');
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
        [$callback, $this->whileReading] = [$this->whileReading, null];
        $callback && $callback();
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
