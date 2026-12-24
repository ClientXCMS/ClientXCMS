<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Core\Gateway;

use App\Abstracts\AbstractGatewayType;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;
use Str;

class BalanceType extends AbstractGatewayType
{
    const UUID = 'balance';

    protected string $name = 'Balance';

    protected string $uuid = self::UUID;

    protected string $image = 'balance-icon.png';

    protected string $icon = 'bi bi-currency-dollar';

    /**
     * The account balance carries no currency of its own: it is held in the store currency.
     */
    public static function acceptsCurrency(?string $currency): bool
    {
        return strtoupper((string) $currency) === strtoupper((string) setting('store_currency', 'EUR'));
    }

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $transactionId = 'ctx-'.Str::uuid();
        $invoice->update(['external_id' => $transactionId]);

        return redirect($dto->returnUri);
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        if (! $invoice->canPayWithBalance()) {
            return redirect()->route('front.invoices.show', $invoice)->with('error', __('client.invoices.balance.currency_mismatch'));
        }
        // Atomic balance debit: the UPDATE ... WHERE balance >= total runs as a
        // single SQL statement, so two parallel invoice payments cannot both
        // succeed with a stale balance read. If the debit fails (insufficient
        // funds or another concurrent payment drained the customer), we fail
        // the invoice instead of silently letting it slip into a paid state.
        $debited = $invoice->customer->tryDeductBalance($invoice->total, 'Payment for invoice #'.$invoice->id);
        if (! $debited) {
            $invoice->fail();
        } elseif (! $invoice->complete(reversible: true)) {
            // Changed, cancelled or already paid by another request since the debit.
            $invoice->customer->addFund((float) $invoice->total, 'Payment not used for invoice #'.$invoice->id);

            return $this->rejectUnsettledPayment($invoice, 'Balance payment given back: the invoice could not be settled');
        }

        return redirect()->route('front.invoices.show', $invoice);
    }

    public function saveConfig(array $data) {}

    public function validate(): array
    {
        return [];
    }
}
