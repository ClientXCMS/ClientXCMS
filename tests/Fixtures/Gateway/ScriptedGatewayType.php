<?php

namespace Tests\Fixtures\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;

/** Records each charge as [day, invoice id], then gives the scripted answer: paid, awaited, refused or an exception. */
class ScriptedGatewayType extends CurrencyBoundGatewayType
{
    const UUID = 'scripted';

    public static array $charges = [];

    public static string|\Throwable $answer = 'paid';

    public static ?\Closure $onCharge = null;

    protected string $uuid = self::UUID;

    public function getSources(Customer $customer): array
    {
        return [new PaymentMethodSourceDTO('scripted_'.$customer->id, 'visa', '4242', '12', '2030', $customer->id, self::UUID)];
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        self::$charges[] = [now()->format('Y-m-d'), $invoice->id];
        if (self::$onCharge) {
            (self::$onCharge)($invoice);
        }
        if (self::$answer instanceof \Throwable) {
            throw self::$answer;
        }
        if (self::$answer === 'paid') {
            $invoice->complete();
        }
        $invoice->update(['external_id' => 'tr_'.$invoice->id]);

        return new GatewayPayInvoiceResultDTO(self::$answer !== 'refused', self::$answer, $invoice, $sourceDTO);
    }
}
