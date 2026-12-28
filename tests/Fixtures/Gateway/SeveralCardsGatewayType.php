<?php

namespace Tests\Fixtures\Gateway;

use App\Abstracts\AbstractGatewayType;
use App\Abstracts\PaymentMethodSourceDTO;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;

class SeveralCardsGatewayType extends AbstractGatewayType
{
    const UUID = 'several-cards';

    /** @var list<string> the cards kept by the provider */
    public static array $cards = [];

    public static ?\Throwable $refusal = null;

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto) {}

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto) {}

    public function getSources(Customer $customer): array
    {
        return array_map(fn (string $card) => new PaymentMethodSourceDTO($card, $card, '4242', '12', '2030', $customer->id, self::UUID), self::$cards);
    }

    public function removeSource(PaymentMethodSourceDTO $sourceDTO)
    {
        if (self::$refusal !== null) {
            throw self::$refusal;
        }
        self::$cards = array_values(array_diff(self::$cards, [$sourceDTO->id]));
    }
}
