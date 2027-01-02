<?php

namespace Tests\Fixtures\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\SettlesWithPaymentToCheck;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Models\Billing\Invoice;
use App\Services\Billing\SavedPaymentService;

/** The payment it took before came to nothing: it asks for a new one, when the invoice allows it. */
class SettlingSourcesGatewayType extends RecordingSourcesGatewayType implements SettlesWithPaymentToCheck
{
    protected string $uuid = self::UUID;

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        SavedPaymentService::attempt($invoice, self::UUID);

        return parent::payInvoice($invoice, $sourceDTO);
    }
}
