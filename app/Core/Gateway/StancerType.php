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
use Stancer\Exceptions\Exception as StancerException;
use Stancer\Exceptions\GoneException;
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
        try {
            $customer = $this->getCustomerStancer($invoice->customer);
            $payment = new Payment;
            $payment->setDescription(__('global.invoice').' '.$invoice->invoice_number);
            $payment->setCurrency($invoice->currency);
            $payment->setAmount($invoice->amountInMinorUnits());
            $payment->setCustomer($customer);
            $payment->setReturnUrl($dto->returnUri);
            $payment->setAuth(true);

            $paymentResponse = $payment->send();
        } catch (\BadMethodCallException|StancerException $e) {
            throw $this->providerFailure('createPayment', $e);
        }
        $invoice->update(['external_id' => $paymentResponse->getId()]);

        return new RedirectResponse($paymentResponse->getPaymentPageUrl());
    }

    private function getCustomerStancer(Customer $customer, bool $create = true): ?\Stancer\Customer
    {
        $stancerId = $customer->getMetadata($this->getEnvironmentFromKey().'_stancer_id');
        if ($stancerId !== null) {
            try {
                $stancerCustomer = new \Stancer\Customer($stancerId);

                return $stancerCustomer;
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
        $this->removeEach([$stancerId], fn (string $id) => $this->forgetReference($id, $customer->id));
    }

    public function forgetReference(string $reference, int $customerId): void
    {
        $this->initStancer();
        $stancerCustomer = new \Stancer\Customer($reference);
        try {
            // The stored id is editable metadata: only the Stancer customer created for this account is deleted.
            if ($stancerCustomer->getExternalId() === (string) $customerId) {
                $stancerCustomer->delete();
            }
        } catch (NotFoundException|GoneException) {
            return;
        }
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $this->initStancer();
        $paymentId = $invoice->external_id;

        try {
            $payment = new Payment($paymentId);
            if ($payment->isSuccess()) {
                // The payment may predate a change of the invoice total: only settle it for the exact amount.
                if (! $invoice->matchesPayment((int) $payment->getAmount(), (string) $payment->getCurrency()?->value)) {
                    return $this->rejectUnsettledPayment($invoice, 'Stancer payment does not settle the invoice');
                }
                $invoice->complete();
            } else {
                $invoice->fail();
            }

            return redirect()->route('front.invoices.show', $invoice);
        } catch (\BadMethodCallException|StancerException $e) {
            throw $this->providerFailure('processPayment', $e);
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

    public function savedSecrets(): array
    {
        return ['private_key' => runtime_env('STANCER_SECRET_KEY')];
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
