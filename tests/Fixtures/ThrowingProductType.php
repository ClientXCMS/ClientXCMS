<?php

namespace Tests\Fixtures;

use App\Contracts\Provisioning\ServerTypeInterface;
use App\Core\NoneProductType;

class ThrowingProductType extends NoneProductType
{
    public const UUID = 'throwing_product_type';

    protected string $uuid = self::UUID;

    public function __construct(private \Throwable $failure) {}

    public function server(): ?ServerTypeInterface
    {
        throw $this->failure;
    }
}
