<?php

namespace Tests\Fixtures;

use App\Abstracts\AbstractServerType;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Exceptions\ExternalApiException;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;

class RefusingDeliveryServerType extends AbstractServerType
{
    public const REASON = 'No free address on node 3';

    protected string $uuid = RecordingServerType::UUID;

    public function __construct(private readonly string $reason = self::REASON) {}

    public function createAccount(Service $service): ServiceStateChangeDTO
    {
        throw new ExternalApiException($this->reason);
    }

    public function upgradeService(Service $service, Product $product): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, false, $this->reason);
    }
}
