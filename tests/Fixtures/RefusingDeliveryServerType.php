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

    public int $created = 0;

    /** @param  string|\Throwable|null  $reason  null delivers the service */
    public function __construct(private readonly string|\Throwable|null $reason = self::REASON) {}

    public function createAccount(Service $service): ServiceStateChangeDTO
    {
        if ($this->reason !== null) {
            throw $this->reason instanceof \Throwable ? $this->reason : new ExternalApiException($this->reason);
        }
        $this->created++;

        return new ServiceStateChangeDTO($service, true, 'Account created');
    }

    public function upgradeService(Service $service, Product $product): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, false, $this->reason);
    }
}
