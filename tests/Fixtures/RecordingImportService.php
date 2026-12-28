<?php

namespace Tests\Fixtures;

use App\Contracts\Provisioning\ImportServiceInterface;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;

class RecordingImportService implements ImportServiceInterface
{
    public const FORM = 'recording-import-form';

    public array $imported = [];

    public array $received = [];

    public array $rules = [];

    public string|\Throwable|null $refusal = null;

    public function import(Service $service, array $data = []): ServiceStateChangeDTO
    {
        if ($this->refusal instanceof \Throwable) {
            throw $this->refusal;
        }
        if ($this->refusal !== null) {
            return new ServiceStateChangeDTO($service, false, $this->refusal);
        }
        $this->imported[] = $service->id;
        $this->received = $data;

        return new ServiceStateChangeDTO($service, true, 'imported');
    }

    public function validate(): array
    {
        return $this->rules;
    }

    public function render(Service $service, array $data = [])
    {
        return '<p>'.self::FORM.'</p>';
    }
}
