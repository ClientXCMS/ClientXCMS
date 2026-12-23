<?php

namespace Tests\Fixtures;

use App\Contracts\Billing\InvoiceItemInterface;
use App\Models\Billing\InvoiceItem;

class ThrowingInvoiceItem implements InvoiceItemInterface
{
    public const TYPE = 'throwing';

    public function __construct(private \Throwable $failure) {}

    public function uuid(): string
    {
        return self::TYPE;
    }

    public function type(): string|array
    {
        return self::TYPE;
    }

    public function relatedType(InvoiceItem $item): mixed
    {
        return null;
    }

    public function tryDeliver(InvoiceItem $item): bool
    {
        throw $this->failure;
    }
}
