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

namespace App\Abstracts;

use App\Contracts\Store\GatewayTypeInterface;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\DTO\Core\Gateway\GatewayUriDTO;
use App\Exceptions\PaymentProviderRemovalException;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Services\Store\GatewayService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use PayPalHttp\HttpException;
use Stancer\Exceptions\HttpException as StancerHttpException;
use Stripe\Exception\ApiErrorException;

abstract class AbstractGatewayType implements GatewayTypeInterface
{
    protected string $name;

    protected string $uuid;

    protected string $image;

    protected string $icon;

    public function icon(): string
    {
        return $this->icon;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function uuid(): string
    {
        return $this->uuid;
    }

    public function checkoutForm(array $context = [])
    {
        return '';
    }

    public function configForm(array $context = [])
    {
        return '';
    }

    public function saveConfig(array $data) {}

    /**
     * Secrets the configuration page masks: field name => saved value, kept when the field is left empty.
     *
     * @return array<string, mixed>
     */
    public function savedSecrets(): array
    {
        return [];
    }

    public function validate(): array
    {
        return [
            'secret-key' => ['required', 'string'],
            'public-key' => ['required', 'string'],
            'endpoint-secret' => ['nullable', 'string'],
        ];
    }

    public function image(): string
    {
        return \Vite::asset('resources/global/'.$this->image);
    }

    public function notification(Gateway $gateway, Request $request)
    {
        return abort(404);
    }

    abstract public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto);

    abstract public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto);

    public function sourceReturn(Request $request)
    {
        return '';
    }

    public function minimalAmount(): float
    {
        return collect(GatewayService::getAvailable())->where('uuid', $this->uuid)->first()->minimal_amount ?? 0;
    }

    public function addSource(Request $request)
    {
        return null;
    }

    public function removeSource(PaymentMethodSourceDTO $sourceDTO)
    {
        return null;
    }

    public function getSources(Customer $customer): array
    {
        return [];
    }

    // Called before an account is deleted: whatever the provider keeps for this customer goes with it.
    public function forgetCustomer(Customer $customer): void
    {
        $sources = collect($this->getSources($customer))->keyBy('id');
        $this->removeEach($sources->keys()->all(), fn (string $id) => $this->removeSource($sources[$id]));
    }

    // Removes one reference left by forgetCustomer(), once the account is gone: already removed is not a failure, any other outcome is thrown.
    public function forgetReference(string $reference, int $customerId): void
    {
        $this->removeSource(new PaymentMethodSourceDTO($reference, '', '', '', '', $customerId, $this->uuid));
    }

    // One refusal does not stop the others: what is left is reported at the end.
    protected function removeEach(array $references, \Closure $remove): void
    {
        $left = [];
        $error = '';
        foreach (array_unique(array_filter($references)) as $reference) {
            try {
                $remove((string) $reference);
            } catch (\Throwable $e) {
                $left[] = (string) $reference;
                $error = self::errorSummary($e);
            }
        }
        if ($left !== []) {
            throw new PaymentProviderRemovalException($left, $error);
        }
    }

    public function sourceForm(): string
    {
        return '';
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        return new GatewayPayInvoiceResultDTO(false, 'Not implemented', $invoice, $sourceDTO);
    }

    public function getSource(Customer $customer, string $sourceId): ?PaymentMethodSourceDTO
    {
        return collect($this->getSources($customer))->where('id', $sourceId)->first();
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        return null;
    }

    /**
     * To define in a gateway that takes the money before the customer comes back and confirms it only then: what the
     * provider was paid for the current reference of this invoice, null when nothing was.
     *
     * @return array{reference: string, amount: int, currency: string}|null amount in minor units
     */
    public function paymentTakenFor(Invoice $invoice): ?array
    {
        return null;
    }

    /** Applies what paymentTakenFor() found, or tells staff about it. */
    protected function settleTakenPayment(Invoice $invoice, array $payment): RedirectResponse
    {
        // The payment may predate a change of the invoice total: only settle it for the exact amount.
        if (! $invoice->matchesPayment($payment['amount'], $payment['currency'])) {
            return $this->refuseTakenPayment($invoice, $payment['reference'], $payment['amount'] / 100, $payment['currency']);
        }
        $invoice->external_id = $payment['reference'];
        try {
            $settled = $invoice->complete();
        } catch (\Exception $e) {
            // The invoice is paid, one of the effects of the payment failed: the page of the invoice says it.
            report($e);

            return redirect()->route('front.invoices.show', $invoice);
        }
        if (! $settled) {
            return $this->refuseTakenPayment($invoice, $payment['reference'], $payment['amount'] / 100, $payment['currency']);
        }

        return redirect()->route('front.invoices.show', $invoice)->with('success', __('store.checkout.success'));
    }

    // A provider message can echo the payer details: only the class and the code of its errors leave the gateway.
    protected function providerFailure(string $operation, \Throwable $e): WrongPaymentException
    {
        return new WrongPaymentException(sprintf('%s %s failed: %s', $this->uuid, $operation, self::errorSummary($e)), (int) self::providerErrorCode($e));
    }

    public static function errorSummary(\Throwable $e): string
    {
        return $e instanceof PaymentProviderRemovalException ? $e->error : sprintf('%s (%s)', class_basename($e), self::providerErrorCode($e));
    }

    protected function logProviderError(string $operation, \Throwable $e, array $context = []): void
    {
        logger()->error('Payment provider error.', ['gateway' => $this->uuid, 'operation' => $operation, 'error' => $e::class, 'code' => self::providerErrorCode($e)] + $context);
    }

    private static function providerErrorCode(\Throwable $e): int|string
    {
        return match (true) {
            $e instanceof ApiErrorException => $e->getStripeCode() ?? $e->getHttpStatus() ?? 0,
            $e instanceof HttpException => $e->statusCode,
            $e instanceof StancerHttpException => (int) $e::getStatus(),
            default => $e->getCode(),
        };
    }

    /** The provider has the money: the history of the invoice keeps it, and the customer is told not to pay again. */
    protected function refuseTakenPayment(Invoice $invoice, string $reference, ?float $paid, ?string $currency): RedirectResponse
    {
        $redirect = redirect()->route('front.invoices.show', $invoice);

        return $invoice->recordUnappliedPayment($reference, $paid, $currency, $this->uuid)
            ? $redirect->with('error', __('client.invoices.payment_not_applied'))
            : $redirect;
    }

    protected function rejectUnsettledPayment(Invoice $invoice, string $logMessage, array $context = []): RedirectResponse
    {
        logger()->warning($logMessage, ['invoice_id' => $invoice->id] + $context);

        return redirect()->route('front.invoices.show', $invoice)->with('error', __('store.checkout.wrong_payment'));
    }
}
