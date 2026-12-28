<?php

namespace Tests\Fixtures\Gateway;

use App\Abstracts\AbstractGatewayType;
use App\Abstracts\PaymentMethodSourceDTO;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;

class CurrencyBoundGatewayType extends AbstractGatewayType
{
    const UUID = 'currency-bound';

    public static array $payments = [];

    protected string $name = 'Currency bound';

    protected string $uuid = self::UUID;

    protected string $image = 'balance-icon.png';

    protected string $icon = 'bi bi-coin';

    public function acceptsCurrency(string $currency): bool
    {
        return $currency === 'USD';
    }

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        self::$payments[] = $invoice->currency;

        return redirect('/paid');
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto) {}

    public function getSources(Customer $customer): array
    {
        return [new PaymentMethodSourceDTO('bound_'.$customer->id, 'visa', '4242', '12', '2030', $customer->id, self::UUID)];
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        self::$payments[] = $invoice->currency;

        return new GatewayPayInvoiceResultDTO(true, 'succeeded', $invoice, $sourceDTO);
    }
}
