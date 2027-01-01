<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2026
 */

namespace App\Core\Gateway;

use App\Abstracts\AbstractGatewayType;
use App\Abstracts\PaymentMethodSourceDTO;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;

class PaymentTypeNotFoundType extends AbstractGatewayType
{
    protected string $icon = 'bi bi-question-circle';

    protected string $image = 'none.png';

    public function __construct(string $uuid)
    {
        $this->name = $uuid;
        $this->uuid = $uuid;
    }

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        throw new WrongPaymentException('Payment type not found');
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        throw new WrongPaymentException('Payment type not found');
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        throw new WrongPaymentException('Payment type not found');
    }

    // Its provider data cannot be reached while the gateway type is not loaded: the account deletion logs it.
    public function forgetCustomer(Customer $customer): void
    {
        throw new WrongPaymentException('Payment type not found');
    }

    public function forgetReference(string $reference, int $customerId): void
    {
        throw new WrongPaymentException('Payment type not found');
    }

    public function minimalAmount(): float
    {
        return 0;
    }
}
