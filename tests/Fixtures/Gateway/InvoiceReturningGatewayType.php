<?php

namespace Tests\Fixtures\Gateway;

use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;

class InvoiceReturningGatewayType extends CurrencyBoundGatewayType
{
    const UUID = 'invoice-returning';

    protected string $uuid = self::UUID;

    public function acceptsCurrency(string $currency): bool
    {
        return true;
    }

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        return $invoice;
    }
}
