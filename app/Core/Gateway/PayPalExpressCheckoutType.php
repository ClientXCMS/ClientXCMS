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
use App\Abstracts\PaymentMethodSourceDTO;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Exceptions\WrongPaymentException;
use App\Helpers\EnvEditor;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Services\Billing\SavedPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PayPalCheckoutSdk\Core\ProductionEnvironment;
use PayPalCheckoutSdk\Core\SandboxEnvironment;
use PayPalCheckoutSdk\Orders\OrdersCaptureRequest;
use PayPalCheckoutSdk\Orders\OrdersCreateRequest;
use PayPalCheckoutSdk\Orders\OrdersGetRequest;
use PayPalCheckoutSdk\Payments\CapturesGetRequest;
use PayPalHttp\HttpClient;
use PayPalHttp\HttpRequest;

class PayPalExpressCheckoutType extends AbstractGatewayType
{
    const UUID = 'paypal_express_checkout';

    protected string $name = 'PayPal Express';

    protected string $uuid = self::UUID;

    protected string $image = 'paypal-icon.png';

    protected string $icon = 'bi bi-paypal';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $order = new OrdersCreateRequest;
        $order->prefer('return=representation');
        // The part paid from the balance is already out of the total, not out of the subtotal and the tax.
        $credit = (float) $invoice->balance > 0 ? round(round($invoice->subtotal, 2) + round($invoice->tax, 2) - round($invoice->total, 2), 2) : 0;
        $order->body = [
            'intent' => 'CAPTURE',
            'application_context' => [
                'return_url' => $dto->returnUri,
                'cancel_url' => $dto->cancelUri,
                'brand_name' => setting('app_name'),
                'locale' => 'en-US',
                'landing_page' => 'BILLING',
                'user_action' => 'PAY_NOW',
            ],
            'purchase_units' => [
                [
                    'reference_id' => $invoice->id,
                    'description' => 'Invoice #'.$invoice->id,
                    'custom_id' => $invoice->id,
                    'amount' => [
                        'currency_code' => $invoice->currency,
                        'value' => number_format($invoice->total, 2, '.', ''),
                        'breakdown' => [
                            'item_total' => [
                                'currency_code' => $invoice->currency,
                                'value' => number_format($invoice->subtotal, 2, '.', ''),
                            ],
                            'tax_total' => [
                                'currency_code' => $invoice->currency,
                                'value' => number_format($invoice->tax, 2, '.', ''),
                            ],
                        ] + ($credit > 0 ? ['discount' => [
                            'currency_code' => $invoice->currency,
                            'value' => number_format($credit, 2, '.', ''),
                        ]] : []),
                    ],
                    'items' => [[
                        'name' => __('global.invoice').' #'.$invoice->id,
                        'quantity' => '1',
                        'category' => 'DIGITAL_GOODS',
                        'unit_amount' => [
                            'currency_code' => $invoice->currency,
                            'value' => number_format($invoice->subtotal, 2, '.', ''),
                        ],
                        'description' => __('global.invoice').' #'.$invoice->id,
                        'sku' => 'invoice-'.$invoice->id,
                    ]],
                ],
            ],
        ];
        try {
            $response = $this->executeClient($order);
        } catch (\Exception $e) {
            throw new WrongPaymentException($e->getMessage());
        }
        $invoice->update(['external_id' => $response->result->id]);
        $result = $response->result;
        $approveLink = collect($result->links)->first(function ($link) {
            return $link->rel === 'approve';
        });

        return redirect($approveLink->href);
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $token = $request->query('token');
        if (! is_string($token) || $token !== $invoice->external_id) {
            throw new WrongPaymentException('Wrong PayPal token');
        }
        $order = $this->executeClient(new OrdersGetRequest($token))->result;
        $unit = $order->purchase_units[0] ?? null;
        $orderAmount = (int) round(((float) ($unit->amount->value ?? 0)) * 100);
        $captured = ($order->status ?? null) === 'COMPLETED';
        // Money already taken is compared by its capture, which tells staff of a difference.
        if (! $unit
            || (string) ($unit->custom_id ?? $unit->reference_id ?? '') !== (string) $invoice->id
            || (! $captured && ! $invoice->matchesPayment($orderAmount, (string) ($unit->amount->currency_code ?? '')))) {
            logger()->warning('PayPal order does not settle the invoice', ['invoice_id' => $invoice->id, 'order' => $token]);
            throw new WrongPaymentException('PayPal order does not match the invoice');
        }
        $result = $captured ? $order : $this->capture($token);
        $capture = $result->purchase_units[0]->payments->captures[0] ?? null;
        if ($capture === null) {
            logger()->warning('PayPal payment is not completed', ['invoice_id' => $invoice->id, 'order' => $token, 'status' => $result->status ?? null]);

            return redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.wrong_payment'));
        }

        try {
            $status = $this->applyCapture($invoice, $capture);
        } catch (\Exception $e) {
            throw new WrongPaymentException($e->getMessage());
        }

        return match ($status) {
            'COMPLETED' => redirect()->route('front.invoices.show', $invoice),
            'PENDING' => redirect()->route('front.invoices.show', $invoice)->with('warning', __('store.checkout.payment_awaiting_confirmation')),
            default => redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.wrong_payment')),
        };
    }

    /** PayPal captures an order once: when its answer is lost or refused, the order tells whether the money was taken. */
    private function capture(string $orderId, ?string $key = null, ?WrongPaymentException &$error = null): object
    {
        $request = new OrdersCaptureRequest($orderId);
        $request->prefer('return=representation');
        if ($key !== null) {
            $request->payPalRequestId($key);
        }
        try {
            return $this->executeClient($request)->result;
        } catch (WrongPaymentException $error) {
            logger()->warning($error->getMessage(), ['order' => $orderId]);

            return $this->executeClient(new OrdersGetRequest($orderId))->result;
        }
    }

    public function validate(): array
    {
        return [
            'client_id' => 'required',
            'client_secret' => 'required',
            'sandbox' => 'required',
        ];
    }

    public function saveConfig(array $data)
    {
        try {
            $clientId = $data['client_id'];
            $clientSecret = $data['client_secret'];
            $live = ! ($data['sandbox'] == 'sandbox');
            if ($live) {
                $client = new HttpClient(new SandboxEnvironment($clientId, $clientSecret));
            } else {
                $client = new HttpClient(new ProductionEnvironment($clientId, $clientSecret));
            }
            $response = $client->execute(new OrdersCreateRequest);
        } catch (\Exception $e) {
            // throw new PaymentConfigException($e->getMessage());
        }
        EnvEditor::updateEnv([
            'PAYPAL_CLIENT_ID' => $data['client_id'],
            'PAYPAL_CLIENT_SECRET' => $data['client_secret'],
            'PAYPAL_SANDBOX' => ! $live ? 'true' : 'false',
        ]);
    }

    public function configForm(array $context = [])
    {
        return view('admin.settings.store.gateways.paypalexpresscheckout', $context);
    }

    private function getClient()
    {
        $clientId = env('PAYPAL_CLIENT_ID');
        $clientSecret = env('PAYPAL_CLIENT_SECRET');
        $sandbox = env('PAYPAL_SANDBOX');

        $mode = $sandbox == 'true' ? 'sandbox' : 'live';

        if ($clientId === null || $clientSecret === null) {
            throw new WrongPaymentException('PayPal client id or secret is not set.');
        }
        if ($mode == 'sandbox') {
            return new HttpClient(new SandboxEnvironment($clientId, $clientSecret));
        }

        return new HttpClient(new ProductionEnvironment($clientId, $clientSecret));
    }

    public function sourceForm(): string
    {
        return view('admin.settings.store.gateways.paypal-source')->render();
    }

    public function sourceReturn(Request $request)
    {
        $token = $request->query('approval_token_id');
        if (! $token) {
            return redirect()->route('front.payment-methods.index')->with('error', __('client.payment-methods.errors.not_found'));
        }
        $req = new HttpRequest('/v3/vault/payment-tokens/', 'POST');
        $req->body = json_encode([
            'approval_token_id' => $token,
            'customer' => ['id' => 'CLIENTXCMS-'.auth()->id()],
            'payment_source' => [
                'token' => [
                    'id' => $token,
                    'type' => 'SETUP_TOKEN',
                ],
            ],
        ]);
        try {
            $resp = $this->executeClient($req);
            if ($resp->statusCode === 200) {
                $source = $resp->result->customer->id;
                /** @var Customer $customer */
                $customer = auth()->user();
                if (! $customer) {
                    logger()->error('Cannot find customer for PayPal source return');

                    return redirect()->route('front.payment-methods.index')->with('error', __('store.checkout.wrong_payment'));
                }
                $customer->attachMetadata('paypal_customer_id', $source);
                if ($customer->getDefaultPaymentMethod() == null) {
                    $customer->setDefaultPaymentMethod($resp->result->payment_tokens[0]->id);
                }

                return redirect()->route('front.payment-methods.index')->with('success', __('client.payment-methods.success'));
            }
        } catch (\Exception $e) {
            logger()->error('PayPal source return error: '.$e->getMessage());

            return redirect()->route('front.payment-methods.index')->with('error', __('client.payment-methods.errors.not_found'));
        }
    }

    public function removeSource(PaymentMethodSourceDTO $sourceDTO)
    {
        $req = new HttpRequest('/v3/vault/payment-tokens/'.$sourceDTO->id, 'DELETE');
        try {
            $resp = $this->executeClient($req);
            if ($resp->statusCode === 204) {
                /** @var Customer $customer */
                $customer = auth()->user();
                if (! $customer) {
                    logger()->error('Cannot find customer for PayPal source removal');

                    return redirect()->route('front.payment-methods.index')->with('error', __('store.checkout.wrong_payment'));
                }
            }
        } catch (\Exception $e) {
            logger()->error('PayPal source removal error: '.$e->getMessage());
        }
    }

    public function addSource(Request $request)
    {
        $req = new HttpRequest('/v3/vault/setup-tokens', 'POST');
        $req->body = json_encode([
            'payment_source' => [
                'paypal' => [
                    'description' => 'Test Content',
                    'usage_pattern' => 'IMMEDIATE',
                    'usage_type' => 'MERCHANT',
                    'customer_type' => 'CONSUMER',
                    'experience_context' => [
                        'shipping_preference' => 'SET_PROVIDED_ADDRESS',
                        'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
                        'brand_name' => setting('app_name'),
                        'locale' => 'en-US',
                        'return_url' => route('gateways.source.return', ['gateway' => 'paypal_express_checkout']),
                        'cancel_url' => route('front.payment-methods.index'),
                    ],
                ],
            ],
            'customer' => ['id' => 'CLIENTXCMS-'.auth()->id()],
        ]);
        try {
            $resp = $this->executeClient($req);
            $approveLink = collect($resp->result->links)->first(fn ($link) => $link->rel === 'approve');

            return redirect($approveLink->href);
        } catch (\Exception $e) {
            throw new WrongPaymentException($e->getMessage());
        }
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        if (! $invoice->customer->getMetadata('paypal_vault_id')) {
            throw new WrongPaymentException('The customer does not have a PayPal vault_id.');
        }
        $capture = $this->captureToFollow($invoice) ?? $this->charge($invoice, $sourceDTO);
        $invoice->attachMetadata('used_payment_method', $sourceDTO->id);
        $status = $this->applyCapture($invoice, $capture);
        SavedPaymentService::answered($invoice, self::UUID);
        if ($status === 'PENDING') {
            return new GatewayPayInvoiceResultDTO(true, __('store.checkout.payment_awaiting_confirmation'), $invoice, $sourceDTO, pending: true);
        }
        $paid = $status === 'COMPLETED' && $invoice->refresh()->status === Invoice::STATUS_PAID;

        return new GatewayPayInvoiceResultDTO($paid, $paid ? 'Done' : __('store.checkout.wrong_payment'), $invoice, $sourceDTO);
    }

    /** What became of the last capture that did not settle the invoice, null once PayPal gave its money back or never took it. */
    private function captureToFollow(Invoice $invoice): ?object
    {
        $reference = $invoice->logs()->whereIn('status', [InvoiceLog::PENDING_INVOICE, InvoiceLog::PAYMENT_MISMATCH])
            ->where('context->gateway', self::UUID)->latest('id')->first()?->context['external_id'] ?? null;
        if (blank($reference) || $invoice->wasSettledBy(self::UUID, $reference) || SavedPaymentService::wasChecked($invoice, $reference)) {
            return null;
        }
        $capture = $this->executeClient(new CapturesGetRequest($reference))->result;

        return in_array($capture->status ?? null, ['DECLINED', 'FAILED', 'REFUNDED'], true) ? null : $capture;
    }

    /** Settles the invoice with a capture completed for its exact amount, and tells staff of the money that does not. */
    private function applyCapture(Invoice $invoice, object $capture): string
    {
        $status = $capture->status ?? '';
        if ($status === 'PENDING') {
            // A capture can stay pending (eCheck, review) in a completed order.
            if ($invoice->logs()->where('status', InvoiceLog::PENDING_INVOICE)->where('context->external_id', $capture->id)->doesntExist()) {
                InvoiceLog::log($invoice, InvoiceLog::PENDING_INVOICE, ['gateway' => self::UUID, 'external_id' => $capture->id]);
            }
        } elseif ($status === 'COMPLETED') {
            $amount = $capture->amount ?? null;
            if ($amount === null || ! $invoice->matchesPayment((int) round((float) $amount->value * 100), (string) $amount->currency_code)) {
                $invoice->recordMismatchedPayment($capture->id, $amount->value ?? null, $amount->currency_code ?? null, self::UUID);

                return 'MISMATCH';
            }
            $invoice->fill(['paymethod' => self::UUID, 'external_id' => $capture->id, 'fees' => $capture->seller_receivable_breakdown->paypal_fee->value ?? 0])->complete();
        } else {
            logger()->warning('PayPal payment is not completed', ['invoice_id' => $invoice->id, 'capture' => $capture->id ?? null, 'capture_status' => $status]);
        }

        return $status;
    }

    /** PayPal gives the order back for a key it remembers, then refuses a second payment under the same invoice_id: the reference is kept until it answers. */
    private function charge(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): object
    {
        $reference = $invoice->id.'-'.SavedPaymentService::attempt($invoice, self::UUID, expires: false);
        $request = new OrdersCreateRequest;
        $request->prefer('return=representation');
        $request->headers['PayPal-Request-Id'] = 'order-'.$reference;
        $request->body = [
            'intent' => 'CAPTURE',
            'purchase_units' => [
                [
                    'reference_id' => $invoice->id,
                    'invoice_id' => $reference,
                    'amount' => [
                        'currency_code' => $invoice->currency,

                        'value' => number_format($invoice->total, 2, '.', ''),
                    ],
                    'description' => 'Payment for Invoice #'.$invoice->id,
                ],
            ],
            'payment_source' => [
                'token' => [
                    'id' => $sourceDTO->id,
                    'type' => 'PAYMENT_METHOD_TOKEN',
                ],
            ],
        ];
        $order = $error = null;
        try {
            $order = $this->executeClient($request)->result;
            if (($order->status ?? null) === 'APPROVED') {
                $order = $this->capture($order->id, 'capture-'.$reference, $error);
            }
        } catch (WrongPaymentException $e) {
            $error ??= $e;
        }
        $capture = $order->purchase_units[0]->payments->captures[0] ?? null;
        if ($capture !== null) {
            return $capture;
        }
        $this->readRefusal($invoice, $reference, $error);

        throw $error ?? new WrongPaymentException('PayPal payment was not completed. Final status: '.($order->status ?? ''));
    }

    /** Without an answer, or with one that speaks of an earlier request, the money may have been taken. */
    private function readRefusal(Invoice $invoice, string $reference, ?WrongPaymentException $error): void
    {
        $message = (string) $error?->getMessage();
        if (Str::contains($message, ['DUPLICATE_INVOICE_ID', 'DUPLICATE_REQUEST_ID'])) {
            $invoice->recordMismatchedPayment($reference, null, null, self::UUID);
        } elseif ($error && (! in_array($error->getCode(), [400, 401, 403, 404, 422], true) || str_contains($message, 'ORDER_ALREADY_CAPTURED'))) {
            return;
        }
        SavedPaymentService::answered($invoice, self::UUID);
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        if ($invoice->external_id) {
            $url = $_ENV['PAYPAL_SANDBOX'] == 'sandbox' ? 'https://www.sandbox.paypal.com/unifiedtransactions/details/payment/' : 'https://www.paypal.com/unifiedtransactions/details/payment/';

            return $url.$invoice->external_id;
        }

        return null;
    }

    public function getSource(Customer $customer, string $sourceId): ?PaymentMethodSourceDTO
    {
        return collect($this->getSources($customer))->where('id', $sourceId)->first();
    }

    public function getSources(Customer $customer): array
    {
        $customer_id = $customer->getMetadata('paypal_customer_id');
        if (! $customer_id) {
            return [];
        }
        $req = new HttpRequest('/v3/vault/payment-tokens?customer_id='.$customer_id, 'GET');
        try {
            $resp = $this->executeClient($req);
        } catch (\Exception $e) {
            return [];
        }

        return collect($resp->result->payment_tokens ?? [])->map(function ($token) use ($customer) {
            return new PaymentMethodSourceDTO(
                $token->id,
                'PayPal',
                '****',
                '-',
                '-',
                $customer->id,
                self::UUID,
                $token->payment_source->paypal->email_address
            );
        })->toArray();
    }

    private function executeClient(HttpRequest $request)
    {
        $client = $this->getClient();
        try {
            $request->headers['Authorization'] = 'Basic '.$client->environment->authorizationString();
            $request->headers['Content-Type'] = 'application/json';

            return $client->execute($request);
        } catch (\Exception $e) {
            throw new WrongPaymentException('PayPal API request failed: '.$e->getMessage(), $e instanceof \PayPalHttp\HttpException ? $e->statusCode : 0);
        }
    }
}
