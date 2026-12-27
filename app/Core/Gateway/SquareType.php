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

class SquareType extends AbstractGatewayType
{
    const UUID = 'square';

    const API_URL_PRODUCTION = 'https://connect.squareup.com/v2';

    const API_URL_SANDBOX = 'https://connect.squareupsandbox.com/v2';

    protected string $name = 'Square';

    protected string $uuid = self::UUID;

    protected string $image = 'square-icon.png';

    protected string $icon = 'bi bi-square';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        try {
            $response = Http::withHeaders($this->getHeaders())
                ->post($this->getApiUrl().'/online-checkout/payment-links', [
                    'idempotency_key' => uniqid('inv_'.$invoice->id.'_', true),
                    'quick_pay' => [
                        'name' => __('global.invoice').' #'.$invoice->id,
                        'price_money' => [
                            'amount' => $invoice->amountInMinorUnits(),
                            'currency' => strtoupper($invoice->currency),
                        ],
                        'location_id' => runtime_env('SQUARE_LOCATION_ID'),
                    ],
                    'checkout_options' => [
                        'redirect_url' => $dto->returnUri,
                    ],
                ]);

            if ($response->failed()) {
                throw new WrongPaymentException('Square refused the payment link', $response->status());
            }

            $paymentLink = $response->json('payment_link');
            $invoice->update(['external_id' => $paymentLink['id']]);

            return redirect($paymentLink['url'], 303);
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
                ->get($this->getApiUrl().'/online-checkout/payment-links/'.$invoice->external_id);
            $orderId = $response->successful() ? $response->json('payment_link.order_id') : null;
            if (! $orderId) {
                return null;
            }
            $orderResponse = Http::withHeaders($this->getHeaders())
                ->get($this->getApiUrl().'/orders/'.$orderId);
            $order = $orderResponse->successful() ? $orderResponse->json('order') : null;
            if (($order['state'] ?? null) !== 'COMPLETED') {
                return null;
            }

            $paid = (int) ($order['total_money']['amount'] ?? -1);

            return [
                'reference' => (string) $invoice->external_id,
                // Links created before the version that asks for every cent asked for this truncated amount.
                'amount' => $paid === (int) ($invoice->amountDue() * 100) ? $invoice->amountInMinorUnits() : $paid,
                'currency' => (string) ($order['total_money']['currency'] ?? ''),
            ];
        } catch (\Exception $e) {
            $this->logProviderError('processPayment', $e, ['invoice_id' => $invoice->id]);

            return null;
        }
    }

    public function validate(): array
    {
        return [
            'access_token' => 'required|string',
            'location_id' => 'required|string',
            'environment' => 'required|in:sandbox,production',
            'webhook_signature_key' => 'nullable|string',
        ];
    }

    public function savedSecrets(): array
    {
        return ['access_token' => runtime_env('SQUARE_ACCESS_TOKEN'), 'webhook_signature_key' => runtime_env('SQUARE_WEBHOOK_SIGNATURE_KEY')];
    }

    public function saveConfig(array $data)
    {
        RuntimeEnvironment::put([
            'SQUARE_ACCESS_TOKEN' => $data['access_token'],
            'SQUARE_LOCATION_ID' => $data['location_id'],
            'SQUARE_ENVIRONMENT' => $data['environment'],
            'SQUARE_WEBHOOK_SIGNATURE_KEY' => $data['webhook_signature_key'] ?? '',
        ]);
    }

    public function configForm(array $context = [])
    {
        return view('admin.settings.store.gateways.square', $context);
    }

    private function getApiUrl(): string
    {
        $environment = runtime_env('SQUARE_ENVIRONMENT', 'sandbox');

        return $environment === 'production' ? self::API_URL_PRODUCTION : self::API_URL_SANDBOX;
    }

    private function getHeaders(): array
    {
        $accessToken = runtime_env('SQUARE_ACCESS_TOKEN');
        if (! $accessToken) {
            throw new WrongPaymentException('Square access token not configured');
        }

        return [
            'Authorization' => 'Bearer '.$accessToken,
            'Content-Type' => 'application/json',
            'Square-Version' => '2024-01-18',
        ];
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        if ($invoice->external_id) {
            $environment = runtime_env('SQUARE_ENVIRONMENT', 'sandbox');
            $baseUrl = $environment === 'production'
                ? 'https://squareup.com/dashboard/sales/transactions/'
                : 'https://squareupsandbox.com/dashboard/sales/transactions/';

            return $baseUrl.$invoice->external_id;
        }

        return null;
    }
}
