<?php

namespace Tests\Fixtures\Gateway;

use App\Abstracts\AbstractGatewayType;
use App\Abstracts\PaymentMethodSourceDTO;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Services\Billing\SavedPaymentService;
use Illuminate\Http\Request;

class RecordingSourcesGatewayType extends AbstractGatewayType
{
    const UUID = 'recording-sources';

    /** @var array<int, float> totals asked by invoice id: each one stays in progress, like a direct debit */
    public static array $debits = [];

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto) {}

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto) {}

    public function getSources(Customer $customer): array
    {
        return [new PaymentMethodSourceDTO('src_'.$customer->id, 'visa', '4242', '12', '30', $customer->id, self::UUID)];
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        SavedPaymentService::attempt($invoice, self::UUID);
        self::$debits[$invoice->id] = (float) $invoice->total;

        return new GatewayPayInvoiceResultDTO(true, 'pending', $invoice, $sourceDTO);
    }
}
