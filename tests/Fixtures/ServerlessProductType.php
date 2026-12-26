<?php

namespace Tests\Fixtures;

use App\Contracts\Provisioning\ServerTypeInterface;
use App\Core\NoneProductType;

class ServerlessProductType extends NoneProductType
{
    public const UUID = 'serverless_product_type';

    protected string $uuid = self::UUID;

    public function server(): ?ServerTypeInterface
    {
        return null;
    }
}
