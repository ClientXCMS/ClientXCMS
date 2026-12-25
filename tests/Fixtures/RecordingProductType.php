<?php

namespace Tests\Fixtures;

use App\Contracts\Provisioning\ServerTypeInterface;
use App\Contracts\Store\ProductDataInterface;
use App\Core\NoneProductType;
use App\Models\Store\Product;

class RecordingProductType extends NoneProductType
{
    protected string $uuid = RecordingServerType::UUID;

    public function __construct(private ServerTypeInterface $driver, private ?ProductDataInterface $data = null) {}

    public function data(?Product $product = null): ?ProductDataInterface
    {
        return $this->data;
    }

    public function server(): ?ServerTypeInterface
    {
        return $this->driver;
    }
}
