<?php

namespace Tests\Fixtures;

use App\Contracts\Provisioning\ServerTypeInterface;
use App\Core\NoneProductType;

class WithoutServerProductType extends NoneProductType
{
    public const UUID = 'without_server_product_type';

    protected string $uuid = self::UUID;

    public function server(): ?ServerTypeInterface
    {
        return null;
    }
}
