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
use App\Core\Environment\RuntimeEnvironment;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Types\SequenceType;
use Mollie\Laravel\Facades\Mollie;

class MollieType extends AbstractGatewayType
{
    const UUID = 'mollie';

    // Invoice metadata: last payment made with a saved method.
    private const DEBIT_KEY = 'mollie_debit_id';

    protected string $name = 'Mollie';

    protected string $uuid = self::UUID;

    protected string $image = 'mollie-icon.png';

    protected string $icon = 'bi bi-credit-card';

    /** @var array<string, string> account id written in each Mollie customer read during the request */
    private array $mollieOwners = [];

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $this->initMollie();
        try {
            $payment = Mollie::api()->payments->create([
                'amount' => [
                    'currency' => strtoupper($invoice->currency),
                    'value' => number_format($invoice->amountDue(), 2, '.', ''),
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
            throw $this->providerFailure('createPayment', $e);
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
            $this->logProviderError('notification', $e);

            return response()->json(['error' => 'Payment not found'], 404);
        }

        $invoiceId = $payment->metadata->invoice_id ?? null;
        if (! $invoiceId) {
            return response()->json(['error' => 'Missing invoice ID in metadata'], 400);
        }

        $invoice = Invoice::find($invoiceId);
        if (! $invoice) {
            return response()->json(['error' => 'Invoice not found'], 404);
        }

        // Invoice numbers repeat between two shops sharing one Mollie account. Payments made before an update have no uuid.
        $invoiceUuid = $payment->metadata->invoice_uuid ?? null;
        if ($invoiceUuid !== null && $invoiceUuid !== $invoice->uuid) {
            return response()->json(['error' => 'Invoice not found'], 404);
        }
        if ($invoice->status === Invoice::STATUS_PAID) {
            if ($payment->isPaid()) {
                $invoice->recordUnappliedPayment($payment->id, (float) $payment->amount->value, $payment->amount->currency, self::UUID);
            }

            return response()->json(['success' => true, 'message' => 'Invoice already paid']);
        }

        $invoice->update(['external_id' => $payment->id]);

        if ($payment->isPaid()) {
            $amountMinor = $this->toMinorUnits((string) ($payment->amount->value ?? ''));
            if ($amountMinor === null || ! $invoice->matchesPayment($amountMinor, (string) ($payment->amount->currency ?? ''))) {
                logger()->warning('Mollie payment does not settle the invoice', ['invoice_id' => $invoice->id]);
                $invoice->recordUnappliedPayment($payment->id, $amountMinor === null ? null : $amountMinor / 100, $payment->amount->currency ?? null, self::UUID);

                return response()->json(['success' => false, 'message' => 'Invoice left pending']);
            }
            // The reference of an invoice settled by another payment is needed for its refund or its dispute.
            if (! $invoice->canPay()) {
                $invoice->recordUnappliedPayment($payment->id, $amountMinor / 100, $payment->amount->currency, self::UUID);

                return response()->json(['success' => false, 'message' => 'Invoice not payable']);
            }
            $invoice->external_id = $payment->id;
            if (! $invoice->complete()) {
                return response()->json(['success' => false, 'message' => 'Payment not applied']);
            }

            return response()->json(['success' => true, 'message' => 'Payment completed']);
        }

        if ($payment->isFailed() || $payment->isExpired() || $payment->isCanceled()) {
            $invoice->clearPaymentInProgress($payment->id);

            return response()->json(['success' => false, 'message' => 'Payment '.$payment->status]);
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

    public function savedSecrets(): array
    {
        return ['api_key' => runtime_env('MOLLIE_KEY')];
    }

    public function saveConfig(array $data)
    {
        RuntimeEnvironment::put([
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
        $apiKey = runtime_env('MOLLIE_KEY');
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
            $mollieCustomerId = $this->ownedMollieCustomerId($customer);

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
            throw $this->providerFailure('addSource', $e);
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
            $customer = Customer::find($sourceDTO->customerId);
            $mollieCustomerId = $customer ? $this->ownedMollieCustomerId($customer) : null;

            if ($mollieCustomerId) {
                Mollie::api()->mandates->revokeForId($mollieCustomerId, $sourceDTO->id);
            }
        } catch (\Exception $e) {
            throw $this->providerFailure('removeSource', $e);
        }
    }

    // The stored id is editable metadata: only the Mollie customer created for this account is used.
    private function ownedMollieCustomerId(Customer $customer): ?string
    {
        $mollieCustomerId = $customer->getMetadata('mollie_customer_id');
        if (! $mollieCustomerId) {
            return null;
        }
        try {
            $this->mollieOwners[$mollieCustomerId] ??= (string) (Mollie::api()->customers->get($mollieCustomerId)->metadata->customer_id ?? '');
        } catch (ApiException $e) {
            // Deleted at Mollie, or created with another key.
            if (in_array($e->getCode(), [404, 410], true)) {
                return null;
            }
            throw $e;
        }

        return $this->mollieOwners[$mollieCustomerId] === (string) $customer->id ? $mollieCustomerId : null;
    }

    public function forgetCustomer(Customer $customer): void
    {
        $mollieCustomerId = $customer->getMetadata('mollie_customer_id');
        if (! $mollieCustomerId) {
            return;
        }
        $this->removeEach([$mollieCustomerId], fn (string $id) => $this->forgetReference($id, $customer->id));
    }

    public function forgetReference(string $reference, int $customerId): void
    {
        $this->initMollie();
        try {
            // The stored id is editable metadata: only the Mollie customer created for this account is deleted.
            $mollieCustomer = Mollie::api()->customers->get($reference);
            if ((string) ($mollieCustomer->metadata->customer_id ?? '') === (string) $customerId) {
                // Mollie revokes the mandates of a deleted customer.
                Mollie::api()->customers->delete($reference);
            }
        } catch (ApiException $e) {
            if (! in_array($e->getCode(), [404, 410], true)) {
                throw $e;
            }
        }
    }

    public function getSources(Customer $customer): array
    {
        $this->initMollie();

        try {
            $mollieCustomerId = $this->ownedMollieCustomerId($customer);
            if (! $mollieCustomerId) {
                return [];
            }
            $mandates = Mollie::api()->mandates->listForId($mollieCustomerId);
        } catch (\Exception $e) {
            $this->logProviderError('getSources', $e, ['customer_id' => $customer->id]);

            return [];
        }

        $sources = [];
        foreach ($mandates as $mandate) {
            if ($mandate->status === 'valid') {
                // Only a card has an expiry date and a card number: a direct debit mandate has a bank account.
                [$year, $month] = explode('-', $mandate->details->cardExpiryDate ?? '') + ['', ''];
                $sources[] = new PaymentMethodSourceDTO(
                    $mandate->id,
                    $mandate->method ?? 'SEPA',
                    substr($mandate->details->cardNumber ?? $mandate->details->consumerAccount ?? '****', -4),
                    $month ?: '-',
                    substr($year, -2) ?: '-',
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

        // Two attempts at the same time (customer, staff, renewal) must not both find that no debit is in progress.
        $lock = Cache::lock('mollie-debit:'.$invoice->id, 60);
        try {
            $lock->block(20);
        } catch (LockTimeoutException) {
            return new GatewayPayInvoiceResultDTO(false, 'Another payment of this invoice is being created', $invoice, $sourceDTO);
        }
        try {
            $current = Invoice::findOrFail($invoice->id);
            if (! $current->canPay()) {
                return new GatewayPayInvoiceResultDTO(false, 'Invoice not payable', $invoice, $sourceDTO);
            }
            if ($debitId = $this->debitInProgress($current)) {
                $current->markPaymentInProgress($debitId);

                return new GatewayPayInvoiceResultDTO(true, 'Payment pending: '.$debitId, $invoice, $sourceDTO, pending: true);
            }

            return $this->createDebit($invoice, $sourceDTO);
        } catch (\Exception $e) {
            $this->logProviderError('payInvoice', $e, ['invoice_id' => $invoice->id]);

            return new GatewayPayInvoiceResultDTO(false, $this->providerFailure('payInvoice', $e)->getMessage(), $invoice, $sourceDTO);
        } finally {
            $lock->release();
        }
    }

    private function createDebit(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        $mollieCustomerId = $this->ownedMollieCustomerId($invoice->customer);
        if (! $mollieCustomerId) {
            return new GatewayPayInvoiceResultDTO(false, 'Customer has no Mollie ID', $invoice, $sourceDTO);
        }
        $payment = Mollie::api()->payments->create([
            'amount' => [
                'currency' => strtoupper($invoice->currency),
                'value' => number_format($invoice->amountDue(), 2, '.', ''),
            ],
            'customerId' => $mollieCustomerId,
            'sequenceType' => 'recurring',
            'mandateId' => $sourceDTO->id,
            'description' => __('global.invoice').' #'.$invoice->id,
            'webhookUrl' => route('gateways.notification', ['gateway' => self::UUID]),
            'metadata' => [
                'invoice_id' => $invoice->id,
                'invoice_uuid' => $invoice->uuid,
                'customer_id' => $invoice->customer->id,
            ],
        ]);

        $invoice->external_id = $payment->id;
        $invoice->attachMetadata(self::DEBIT_KEY, $payment->id);
        $invoice->attachMetadata('used_payment_method', $sourceDTO->id);

        if ($payment->isPaid()) {
            if (! $invoice->complete()) {
                return new GatewayPayInvoiceResultDTO(false, 'Payment taken but not applied: '.$payment->id, $invoice, $sourceDTO);
            }

            return new GatewayPayInvoiceResultDTO(true, 'Payment completed', $invoice, $sourceDTO);
        }

        $invoice->save();
        $invoice->markPaymentInProgress($payment->id);

        return new GatewayPayInvoiceResultDTO(true, 'Payment pending: '.$payment->status, $invoice, $sourceDTO, pending: true);
    }

    // A direct debit stays pending for days: a second payment of the same invoice would take the money twice.
    private function debitInProgress(Invoice $invoice): ?string
    {
        // Any other attempt replaces the external id: it is only read for the debits made before this key existed.
        $ids = array_unique(array_filter([(string) $invoice->getMetadata(self::DEBIT_KEY), (string) $invoice->external_id]));
        foreach ($ids as $id) {
            if (! str_starts_with($id, 'tr_')) {
                continue;
            }
            try {
                $payment = Mollie::api()->payments->get($id);
            } catch (ApiException $e) {
                // Unknown to this Mollie account, after a change of key for instance.
                if ($e->getCode() === 404) {
                    continue;
                }
                throw $e;
            }
            // Paid: the money is taken, the notification that settles the invoice is on its way.
            if ($payment->sequenceType === SequenceType::SEQUENCETYPE_RECURRING && ($payment->isOpen() || $payment->isPending() || $payment->isPaid())) {
                return $id;
            }
        }

        return null;
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        if ($invoice->external_id) {
            $testMode = RuntimeEnvironment::flag('MOLLIE_TEST_MODE', true);
            $baseUrl = $testMode
                ? 'https://my.mollie.com/dashboard/org_1/payments/'
                : 'https://my.mollie.com/dashboard/payments/';

            return $baseUrl.$invoice->external_id;
        }

        return null;
    }
}
