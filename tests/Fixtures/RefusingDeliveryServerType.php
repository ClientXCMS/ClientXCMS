<?php

namespace Tests\Fixtures;

use App\Abstracts\AbstractServerType;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Exceptions\ExternalApiException;
use App\Models\Provisioning\Service;

class RefusingDeliveryServerType extends AbstractServerType
{
    public const REASON = 'No free address on node 3';

    protected string $uuid = RecordingServerType::UUID;

    public function createAccount(Service $service): ServiceStateChangeDTO
    {
        throw new ExternalApiException(self::REASON);
    }
}
