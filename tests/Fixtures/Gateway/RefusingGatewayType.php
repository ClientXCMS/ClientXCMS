<?php

namespace Tests\Fixtures\Gateway;

use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;

class RefusingGatewayType extends RecordingSourcesGatewayType
{
    public const UUID = 'refusing';

    public const REPLY = 'provider reply for /srv/app/storage';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        throw new WrongPaymentException(self::REPLY);
    }
}
