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

/** Records each charge as [day, invoice id], then gives the scripted answer: paid, awaited, refused or an exception. */
class ScriptedGatewayType extends AbstractGatewayType
{
    const UUID = 'scripted';

    public static array $charges = [];

    public static string|\Throwable $answer = 'paid';

    public static ?\Closure $onCharge = null;

    public static ?\Closure $onReturn = null;

    protected string $uuid = self::UUID;

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto) {}

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        self::$onReturn && (self::$onReturn)($invoice);

        return redirect()->route('front.invoices.show', $invoice);
    }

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
