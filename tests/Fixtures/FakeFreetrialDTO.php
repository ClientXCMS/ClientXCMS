<?php

namespace Tests\Fixtures;

use App\Models\Billing\InvoiceItem;

class FakeFreetrialDTO
{
    private FakeFreetrialConfig $config;

    public function __construct(int $configId, InvoiceItem $invoiceItem)
    {
        $this->config = FakeFreetrialConfig::find($configId);
    }

    public function getConfig(): FakeFreetrialConfig
    {
        return $this->config;
    }
}
