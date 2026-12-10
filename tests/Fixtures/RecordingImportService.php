<?php

namespace Tests\Fixtures;

use App\Contracts\Provisioning\ImportServiceInterface;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;

class RecordingImportService implements ImportServiceInterface
{
    public const FORM = 'recording-import-form';

    public array $imported = [];

    public function import(Service $service, array $data = []): ServiceStateChangeDTO
    {
        $this->imported[] = $service->id;

        return new ServiceStateChangeDTO($service, true, 'imported');
    }

    public function validate(): array
    {
        return [];
    }

    public function render(Service $service, array $data = [])
    {
        return '<p>'.self::FORM.'</p>';
    }
}
