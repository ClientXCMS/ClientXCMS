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
use App\Contracts\Store\SettlesWithPaymentToCheck;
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
use Illuminate\Support\Facades\Auth;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Resources\Payment;
use Mollie\Api\Types\SequenceType;
use Mollie\Laravel\Facades\Mollie;

class MollieType extends AbstractGatewayType implements SettlesWithPaymentToCheck
{
    const UUID = 'mollie';

    protected string $name = 'Mollie';

    protected string $uuid = self::UUID;

    protected string $image = 'mollie-icon.png';

    protected string $icon = 'bi bi-credit-card';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $this->initMollie();
        try {
            $payment = Mollie::api()->payments->create([
                'amount' => [
                    'currency' => strtoupper($invoice->currency),
                    'value' => number_format($invoice->total, 2, '.', ''),
                ],
                'description' => __('global.invoice').' #'.$invoice->id,
                'redirectUrl' => $dto->returnUri,
                'webhookUrl' => $dto->notificationUri,
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'invoice_uuid' => $invoice->uuid,
                    'customer_id' => $invoice->customer->id,
                ],
            ]);

            $invoice->update(['external_id' => $payment->id]);

            return redirect($payment->getCheckoutUrl(), 303);
        } catch (\Exception $e) {
            throw new WrongPaymentException('Mollie payment creation failed: '.$e->getMessage());
        }
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        return redirect()->route('front.invoices.show', $invoice);
    }

    public function notification(Gateway $gateway, Request $request)
    {
        $this->initMollie();

        $paymentId = $request->input('id');
        if (! $paymentId) {
            return response()->json(['error' => 'Missing payment ID'], 400);
        }

        try {
            $payment = Mollie::api()->payments->get($paymentId);
        } catch (\Exception $e) {
            logger()->error('Mollie webhook error: '.$e->getMessage());

            return response()->json(['error' => 'Payment not found'], 404);
        }

        $invoiceId = $payment->metadata->invoice_id ?? null;
        if (! $invoiceId) {
            return response()->json(['error' => 'Missing invoice ID in metadata'], 400);
        }

        $invoice = Invoice::withTrashed()->find($invoiceId);
        if (! $invoice) {
            return response()->json(['error' => 'Invoice not found'], 404);
        }
        // A payment opened before the update names its customer and its notification address only.
        $uuid = $payment->metadata->invoice_uuid ?? null;
        $ownPayment = $uuid !== null ? $uuid === $invoice->uuid
            : (string) ($payment->metadata->customer_id ?? '') === (string) $invoice->customer_id
                && $this->isAddressOfShop($payment->webhookUrl ?? null, 'gateways.notification', ['gateway' => self::UUID]);
        if (! $ownPayment) {
            logger()->warning('Mollie payment of another invoice', ['invoice_id' => $invoice->id, 'payment' => $payment->id]);

            return response()->json(['error' => 'Invoice not found'], 404);
        }

        if ($payment->isFailed() || $payment->isExpired() || $payment->isCanceled()) {
            // A former page says nothing of the last one.
            if ($invoice->external_id === $payment->id || SavedPaymentService::isAwaited($invoice, $payment->id)) {
                $invoice->endPayment($payment->isFailed() ? InvoiceLog::FAILED_INVOICE : InvoiceLog::PAYMENT_LEFT, self::UUID, $payment->id);
            }

            return response()->json(['success' => false, 'message' => 'Payment '.$payment->status]);
        }

        if ($payment->isPaid()) {
            return $this->settle($invoice, $payment)
                ? response()->json(['success' => true, 'message' => 'Payment completed'])
                : response()->json(['success' => false, 'message' => 'Invoice left pending']);
        }

        if ($payment->isPending() && $invoice->canPay()) {
            SavedPaymentService::recordTaken($invoice, self::UUID, $payment->id);
        }

        return response()->json(['success' => true, 'message' => 'Payment status: '.$payment->status]);
    }

    public function validate(): array
    {
        return [
            'api_key' => 'required|string',
            'test_mode' => 'required|in:live,test',
        ];
    }

    public function saveConfig(array $data)
    {
        EnvEditor::updateEnv([
            'MOLLIE_KEY' => $data['api_key'],
            'MOLLIE_TEST_MODE' => $data['test_mode'] === 'test' ? 'true' : 'false',
        ]);
    }

    public function configForm(array $context = [])
    {
        return view('admin.settings.store.gateways.mollie', $context);
    }

    private function toMinorUnits(string $value): ?int
    {
        if (preg_match('/^(\d+)\.(\d{2})$/', $value, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * 100 + (int) $matches[2];
    }

    private function initMollie(): void
    {
        $apiKey = env('MOLLIE_KEY');
        if (! $apiKey) {
            throw new WrongPaymentException('Mollie API key not configured');
        }
    }

    public function sourceForm(): string
    {
        return view('admin.settings.store.gateways.mollie-source')->render();
    }

    public function addSource(Request $request)
    {
        $this->initMollie();

        /** @var Customer $customer */
        $customer = $request->user('web');
        if (! $customer) {
            return null;
        }

        try {
            // Get or create Mollie customer
            $mollieCustomerId = $customer->getMetadata('mollie_customer_id');

            if (! $mollieCustomerId) {
                $mollieCustomer = Mollie::api()->customers->create([
                    'name' => $customer->firstname.' '.$customer->lastname,
                    'email' => $customer->email,
                    'metadata' => ['customer_id' => $customer->id],
                ]);
                $mollieCustomerId = $mollieCustomer->id;
                $customer->attachMetadata('mollie_customer_id', $mollieCustomerId);
            }

            // Create first payment to set up mandate
            $payment = Mollie::api()->payments->create([
                'amount' => [
                    'currency' => 'EUR',
                    'value' => '0.01',
                ],
                'customerId' => $mollieCustomerId,
                'sequenceType' => 'first',
                'description' => 'Setup payment method',
                'redirectUrl' => route('gateways.source.return', ['gateway' => self::UUID]),
                'webhookUrl' => route('gateways.notification', ['gateway' => self::UUID]),
            ]);

            return redirect($payment->getCheckoutUrl(), 303);
        } catch (\Exception $e) {
            logger()->error('Mollie add source error: '.$e->getMessage());

            return null;
        }
    }

    public function sourceReturn(Request $request)
    {
        /** @var Customer $customer */
        $customer = Auth::guard('web')->user();
        if (! $customer) {
            return redirect()->route('front.payment-methods.index')->with('error', __('client.payment-methods.errors.not_found'));
        }

        return redirect()->route('front.payment-methods.index')->with('success', __('client.payment-methods.success'));
    }

    public function removeSource(PaymentMethodSourceDTO $sourceDTO)
    {
        $this->initMollie();

        try {
            /** @var Customer $customer */
            $customer = Auth::guard('web')->user();
            $mollieCustomerId = $customer->getMetadata('mollie_customer_id');

            if ($mollieCustomerId) {
                Mollie::api()->mandates->revokeForId($mollieCustomerId, $sourceDTO->id);
            }
        } catch (\Exception $e) {
            logger()->error('Mollie remove source error: '.$e->getMessage());
        }
    }

    public function getSources(Customer $customer): array
    {
        $this->initMollie();

        $mollieCustomerId = $customer->getMetadata('mollie_customer_id');
        if (! $mollieCustomerId) {
            return [];
        }

        try {
            $mandates = Mollie::api()->mandates->listForId($mollieCustomerId);
        } catch (\Exception $e) {
            logger()->error('Mollie get sources error: '.$e->getMessage());

            return [];
        }

        $sources = [];
        foreach ($mandates as $mandate) {
            if ($mandate->status === 'valid') {
                [$year, $month] = explode('-', $mandate->details->cardExpiryDate);
                $sources[] = new PaymentMethodSourceDTO(
                    $mandate->id,
                    $mandate->method ?? 'SEPA',
                    $mandate->details->cardNumber ?? '****',
                    substr($year, -2),
                    $month,
                    $customer->id,
                    self::UUID,
                    $mandate->details->consumerName ?? null
                );
            }
        }

        return $sources;
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        $this->initMollie();

        $mollieCustomerId = $sourceDTO->customer()->getMetadata('mollie_customer_id');
        if (! $mollieCustomerId) {
            return new GatewayPayInvoiceResultDTO(false, 'Customer has no Mollie ID', $invoice, $sourceDTO);
        }

        try {
            $payment = $this->debitToFollow($invoice) ?? $this->debit($invoice, [
                'amount' => [
                    'currency' => strtoupper($invoice->currency),
                    'value' => number_format($invoice->total, 2, '.', ''),
                ],
                'customerId' => $mollieCustomerId,
                'sequenceType' => SequenceType::SEQUENCETYPE_RECURRING,
                'mandateId' => $sourceDTO->id,
                'description' => __('global.invoice').' #'.$invoice->id,
                'webhookUrl' => route('gateways.notification', ['gateway' => self::UUID]),
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'invoice_uuid' => $invoice->uuid,
                    'customer_id' => $invoice->customer->id,
                ],
            ]);

            $invoice->fill(['external_id' => $payment->id]);
            $invoice->attachMetadata('used_payment_method', $sourceDTO->id);

            if ($payment->isPaid() && $this->settle($invoice, $payment)) {
                $result = new GatewayPayInvoiceResultDTO(true, 'Payment completed', $invoice, $sourceDTO);
            } elseif ($payment->isOpen() || $payment->isPending()) {
                $result = SavedPaymentService::inProgress($invoice, $sourceDTO, $payment->id);
            } else {
                $result = new GatewayPayInvoiceResultDTO(false, __('store.checkout.wrong_payment'), $invoice, $sourceDTO);
            }
            SavedPaymentService::answered($invoice, self::UUID);

            return $result;
        } catch (\Exception $e) {
            logger()->error('Mollie payInvoice error: '.$e->getMessage());

            return new GatewayPayInvoiceResultDTO(false, $e->getMessage(), $invoice, $sourceDTO);
        }
    }

    /** Settles the invoice with a payment of its exact amount, and tells staff of another one. True once this payment settled it. */
    private function settle(Invoice $invoice, Payment $payment): bool
    {
        if ($this->isGivenBack($payment)) {
            return false;
        }
        $value = $payment->amount->value ?? null;
        $amountMinor = $this->toMinorUnits((string) $value);
        $givenBack = $this->givenBack($payment);
        if ($givenBack > 0 || $amountMinor === null || ! $invoice->matchesPayment($amountMinor, (string) ($payment->amount->currency ?? ''))) {
            $invoice->recordMismatchedPayment($payment->id, $givenBack > 0 ? (float) $value - $givenBack : $value, $payment->amount->currency ?? null, self::UUID);

            return false;
        }

        return $invoice->fill(['paymethod' => self::UUID, 'external_id' => $payment->id])->complete();
    }

    /** Mollie keeps the status of a payment that the shop refunded or that the bank charged back. */
    private function givenBack(Payment $payment): float
    {
        return round($payment->getAmountRefunded() + $payment->getAmountChargedBack(), 2);
    }

    private function isGivenBack(Payment $payment): bool
    {
        return $this->givenBack($payment) > 0 && $this->givenBack($payment) >= (float) ($payment->amount->value ?? 0);
    }

    /** A direct debit stays in progress for days. Before its history named it, the invoice only kept its reference. */
    private function debitToFollow(Invoice $invoice): ?Payment
    {
        $payment = null;
        // Asked last: the payment that its history names is an earlier one.
        $attempt = SavedPaymentService::unansweredAttempt($invoice, self::UUID);
        if ($attempt && $customerId = SavedPaymentService::accountOfAttempt($attempt) ?? $invoice->customer->getMetadata('mollie_customer_id')) {
            $payment = $this->known(fn () => collect(Mollie::api()->customerPayments->listForId($customerId, null, 250))
                ->first(fn (Payment $payment) => ($payment->metadata->invoice_uuid ?? null) === $invoice->uuid && ($payment->metadata->attempt ?? null) === $attempt));
        }
        if ($payment === null) {
            $id = (string) (SavedPaymentService::paymentToFollow($invoice, self::UUID) ?? $invoice->external_id);
            $payment = str_starts_with($id, 'tr_') ? $this->known(fn () => Mollie::api()->payments->get($id)) : null;
        }

        if ($payment && ($invoice->alreadyCounted(self::UUID, $payment->id) || $this->isGivenBack($payment))) {
            SavedPaymentService::answered($invoice, self::UUID);

            return null;
        }

        // A page left open holds back nothing, until the customer pays on it.
        return $payment?->isPaid() || $payment?->isPending() || $payment?->sequenceType === SequenceType::SEQUENCETYPE_RECURRING && $payment->isOpen() ? $payment : null;
    }

    /** Null for what this Mollie account does not know, after a change of key for instance. */
    private function known(\Closure $read): ?Payment
    {
        return rescue($read, fn ($e) => $e->getCode() === 404 ? null : throw $e, false);
    }

    private function debit(Invoice $invoice, array $parameters): Payment
    {
        $attempt = SavedPaymentService::attempt($invoice, self::UUID, account: $parameters['customerId']);
        $parameters['metadata']['attempt'] = $attempt;
        try {
            return Mollie::api()->setIdempotencyKey('invoice-'.$invoice->uuid.'-'.$attempt)->payments->create($parameters);
        } catch (ApiException $e) {
            // Without an answer, or with one that speaks of the first request, the debit may exist.
            if (in_array($e->getCode(), [401, 403, 404, 422], true)) {
                SavedPaymentService::answered($invoice, self::UUID);
            }
            throw $e;
        }
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        if ($invoice->external_id) {
            $testMode = env('MOLLIE_TEST_MODE', 'true') === 'true';
            $baseUrl = $testMode
                ? 'https://my.mollie.com/dashboard/org_1/payments/'
                : 'https://my.mollie.com/dashboard/payments/';

            return $baseUrl.$invoice->external_id;
        }

        return null;
    }
}
