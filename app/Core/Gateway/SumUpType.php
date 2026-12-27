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
use App\Core\Environment\RuntimeEnvironment;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class SumUpType extends AbstractGatewayType
{
    const UUID = 'sumup';

    const API_URL = 'https://api.sumup.com/v0.1';

    protected string $name = 'SumUp';

    protected string $uuid = self::UUID;

    protected string $image = 'sumup-icon.png';

    protected string $icon = 'bi bi-credit-card-2-front';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->post(self::API_URL.'/checkouts', [
                    'checkout_reference' => 'INV-'.$invoice->id.'-'.uniqid(),
                    'amount' => $invoice->amountDue(),
                    'currency' => strtoupper($invoice->currency),
                    'merchant_code' => runtime_env('SUMUP_MERCHANT_CODE'),
                    'description' => __('global.invoice').' #'.$invoice->id,
                    'return_url' => $dto->returnUri,
                ]);

            if ($response->failed()) {
                throw new WrongPaymentException('SumUp refused the checkout', $response->status());
            }

            $checkout = $response->json();
            $checkoutId = $checkout['id'];

            $invoice->update(['external_id' => $checkoutId]);

            // Build hosted checkout URL
            $checkoutUrl = 'https://api.sumup.com/v0.1/checkouts/'.$checkoutId;

            return redirect($checkoutUrl, 303);
        } catch (\Exception $e) {
            throw $this->providerFailure('createPayment', $e);
        }
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $payment = $this->paymentTakenFor($invoice);

        return $payment !== null ? $this->settleTakenPayment($invoice, $payment) : redirect()->route('front.invoices.show', $invoice);
    }

    public function paymentTakenFor(Invoice $invoice): ?array
    {
        if (! $invoice->external_id) {
            return null;
        }
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->get(self::API_URL.'/checkouts/'.$invoice->external_id);
            $checkout = $response->successful() ? $response->json() : null;
            if (($checkout['status'] ?? null) !== 'PAID') {
                return null;
            }

            return [
                'reference' => (string) (($checkout['transaction_id'] ?? null) ?: $invoice->external_id),
                'amount' => (int) round((float) ($checkout['amount'] ?? 0) * 100),
                'currency' => (string) ($checkout['currency'] ?? ''),
            ];
        } catch (\Exception $e) {
            $this->logProviderError('processPayment', $e, ['invoice_id' => $invoice->id]);

            return null;
        }
    }

    public function validate(): array
    {
        return [
            'api_key' => 'required|string',
            'merchant_code' => 'required|string',
        ];
    }

    public function savedSecrets(): array
    {
        return ['api_key' => runtime_env('SUMUP_API_KEY')];
    }

    public function saveConfig(array $data)
    {
        RuntimeEnvironment::put([
            'SUMUP_API_KEY' => $data['api_key'],
            'SUMUP_MERCHANT_CODE' => $data['merchant_code'],
        ]);
    }

    public function configForm(array $context = [])
    {
        return view('admin.settings.store.gateways.sumup', $context);
    }

    private function getHeaders(): array
    {
        $apiKey = runtime_env('SUMUP_API_KEY');
        if (! $apiKey) {
            throw new WrongPaymentException('SumUp API key not configured');
        }

        return [
            'Authorization' => 'Bearer '.$apiKey,
            'Content-Type' => 'application/json',
        ];
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        if ($invoice->external_id) {
            return 'https://me.sumup.com/transactions/'.$invoice->external_id;
        }

        return null;
    }
}
