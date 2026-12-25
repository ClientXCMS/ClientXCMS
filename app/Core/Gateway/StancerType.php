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
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Stancer\Config;
use Stancer\Exceptions\NotFoundException;
use Stancer\Payment;

class StancerType extends AbstractGatewayType
{
    const UUID = 'stancer';

    protected string $name = 'Stancer';

    protected string $uuid = self::UUID;

    protected string $image = 'stripe-icon.png';

    protected string $icon = 'bi bi-credit-card-2-front';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $this->initStancer();
        $customer = $this->getCustomerStancer($invoice->customer);
        try {
            $payment = new Payment;
            $payment->setDescription(__('global.invoice').' '.$invoice->invoice_number);
            $payment->setCurrency($invoice->currency);
        } catch (\BadMethodCallException $e) {
            throw new WrongPaymentException($e->getMessage());
        }
        $payment->setAmount($invoice->amountInMinorUnits());
        $payment->setCustomer($customer);
        $payment->setReturnUrl($dto->returnUri);
        $payment->setAuth(true);

        $paymentResponse = $payment->send();
        $invoice->update(['external_id' => $paymentResponse->getId()]);

        return new RedirectResponse($paymentResponse->getPaymentPageUrl());
    }

    private function getCustomerStancer(Customer $customer, bool $create = true): ?\Stancer\Customer
    {
        $stancerId = $customer->getMetadata($this->getEnvironmentFromKey().'_stancer_id');
        if ($stancerId !== null) {
            try {
                $stancerCustomer = new \Stancer\Customer($stancerId);
                // The stored id is editable metadata: only the Stancer customer created for this account is used.
                if ($stancerCustomer->getExternalId() === (string) $customer->id) {
                    return $stancerCustomer;
                }
            } catch (\Stancer\Exceptions\NotFoundException $e) {

            }
        }
        if ($create) {
            $stancerCustomer = new \Stancer\Customer;
            $stancerCustomer->setEmail($customer->email);
            $stancerCustomer->setExternalId((string) $customer->id);
            $stancerCustomer->send();
            $customer->attachMetadata($this->getEnvironmentFromKey().'_stancer_id', $stancerCustomer->getId());
            $customer->save();

            return $stancerCustomer;
        }

        return null;
    }

    public function forgetCustomer(Customer $customer): void
    {
        if (! $this->isConfigured()) {
            return;
        }
        $stancerId = $customer->getMetadata($this->getEnvironmentFromKey().'_stancer_id');
        if ($stancerId === null) {
            return;
        }
        $this->initStancer();
        $stancerCustomer = new \Stancer\Customer($stancerId);
        try {
            // The stored id is editable metadata: only the Stancer customer created for this account is deleted.
            if ($stancerCustomer->getExternalId() !== (string) $customer->id) {
                return;
            }
        } catch (NotFoundException) {
            return;
        }
        $stancerCustomer->delete();
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $payment = $this->paymentTakenFor($invoice);
        if ($payment !== null) {
            return $this->settleTakenPayment($invoice, $payment);
        }
        $invoice->fail();

        return redirect()->route('front.invoices.show', $invoice);
    }

    public function paymentTakenFor(Invoice $invoice): ?array
    {
        if (! $invoice->external_id) {
            return null;
        }
        $this->initStancer();
        try {
            $payment = new Payment($invoice->external_id);

            return $payment->isSuccess() ? [
                'reference' => (string) $invoice->external_id,
                'amount' => (int) $payment->getAmount(),
                'currency' => (string) $payment->getCurrency()?->value,
            ] : null;
        } catch (\BadMethodCallException $e) {
            throw new WrongPaymentException($e->getMessage());
        }
    }

    public function validate(): array
    {
        return [
            'private_key' => 'required|string',
            'public_key' => 'required|string',
        ];
    }

    public function configForm(array $context = [])
    {
        return view('admin.settings.store.gateways.stancer', $context);
    }

    public function saveConfig(array $data)
    {
        RuntimeEnvironment::put([
            'STANCER_SECRET_KEY' => $data['private_key'],
            'STANCER_PUBLIC_KEY' => $data['public_key'],
        ]);
    }

    private function isConfigured(): bool
    {
        return filled(runtime_env('STANCER_SECRET_KEY')) && filled(runtime_env('STANCER_PUBLIC_KEY'));
    }

    private function initStancer(): void
    {
        if (! $this->isConfigured()) {
            throw new WrongPaymentException('Stancer gateway is not configured.');
        }
        Config::setGlobal(app(Config::class, ['keys' => [
            'secret_key' => runtime_env('STANCER_SECRET_KEY'),
            'public_key' => runtime_env('STANCER_PUBLIC_KEY'),
        ]]));
    }

    private function getEnvironmentFromKey(): string
    {
        if (! $this->isConfigured()) {
            throw new WrongPaymentException('Stancer gateway is not configured.');
        }

        return str_starts_with(runtime_env('STANCER_SECRET_KEY'), 'stest_') ? 'test' : 'live';
    }
}
