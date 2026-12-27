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
use App\Exceptions\PaymentProviderRemovalException;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use Illuminate\Http\Request;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Stripe;
use Stripe\StripeClient;

class StripeType extends AbstractGatewayType
{
    const UUID = 'stripe';

    const VERSION = '2023-10-16';

    const CHECKOUT_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
    ];

    // An example, not the secret of a Stripe account.
    private const EXAMPLE_WEBHOOK_SECRET = 'sandbox';

    protected string $name = 'Stripe';

    protected string $uuid = self::UUID;

    private ?StripeClient $stripe = null;

    protected string $image = 'stripe-icon.png';

    protected string $icon = 'bi bi-stripe';

    public function createPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        $this->initStripe();
        try {
            $customer = $this->getCustomerStripe($invoice->customer);
            $session = \Stripe\Checkout\Session::create([
                'customer' => $customer->id,
                'payment_method_types' => $this->getPaymentMethodTypes(),
                'line_items' => $this->lineItems($invoice, ($customer->tax_exempt ?? 'none') === 'none'),
                'mode' => 'payment',
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'user_id' => $invoice->customer->id,
                ],
                'success_url' => $dto->returnUri,
                'cancel_url' => $dto->cancelUri,
            ]);
        } catch (ApiErrorException $e) {
            throw $this->providerFailure('createPayment', $e);
        }

        return redirect($session->url);
    }

    public function processPayment(Invoice $invoice, Gateway $gateway, Request $request, GatewayUriDTO $dto)
    {
        return redirect()->route('front.invoices.show', $invoice);
    }

    public function notification(Gateway $gateway, Request $request)
    {
        $signature = $request->header('Stripe-Signature');
        if (! self::hasWebhookSecret()) {
            logger()->warning('Stripe webhook refused', ['reason' => 'No webhook secret of the Stripe account is saved']);

            return response()->json(['error' => 'Stripe webhook secret not found'], 400);
        }
        try {
            $event = \Stripe\Webhook::constructEvent(
                $request->getContent(),
                $signature,
                runtime_env('STRIPE_WEBHOOK_SECRET')
            );
            $this->initStripe();
            if (in_array($event->type, self::CHECKOUT_EVENTS, true)) {

                $object = $event->data->object;
                $id = $object->metadata->invoice_id ?? 0;
                $invoice = Invoice::find($id);
                if ($invoice == null) {
                    return response()->json(['error' => 'Invoice not found'], 400);
                }
                // Webhook idempotency: Stripe retries delivery on 5xx and on
                // network drops. Combined with the atomic state transition in
                // Invoice::complete(), an early return here also avoids the
                // wasteful PaymentIntent API call on every replay.
                if ($invoice->status === Invoice::STATUS_PAID) {
                    // The page of a former attempt can still be paid after the invoice was settled otherwise.
                    if (($object->payment_status ?? null) === 'paid') {
                        $this->recordUnappliedSession($invoice, $object);
                    }

                    return response()->json(['success' => 'Invoice already paid']);
                }
                if ($event->type === 'checkout.session.async_payment_failed') {
                    $invoice->clearPaymentInProgress((string) $object->id);
                    if ($invoice->status !== Invoice::STATUS_PENDING) {
                        logger()->warning('Stripe async payment failure ignored on a closed invoice', ['invoice_id' => $invoice->id]);

                        return response()->json(['success' => false, 'message' => 'Invoice not pending']);
                    }
                    $invoice->fail();

                    return response()->json(['success' => 'Invoice failed']);
                }
                $received = (int) ($object->amount_total ?? $object->amount_subtotal);
                if ($object->payment_status === 'paid' && $this->isPartialPayment($invoice, $object, $received)) {
                    $recorded = $invoice->recordPartialPayment((string) $object->payment_intent, $received / 100, self::UUID);
                    logger()->warning('Stripe checkout session does not settle the invoice', ['invoice_id' => $invoice->id, 'external_id' => $object->payment_intent, 'recorded' => $recorded]);

                    return response()->json(['success' => false, 'message' => 'Invoice left pending']);
                }
                // amount_subtotal excludes the exclusive tax Stripe adds on top of unit_amount, so it is the figure sent at session creation.
                if ($object->payment_status !== 'paid' || ! $invoice->matchesPayment((int) $object->amount_subtotal, (string) $object->currency)) {
                    logger()->warning('Stripe checkout session does not settle the invoice', ['invoice_id' => $invoice->id, 'event' => $event->type]);
                    if ($object->payment_status === 'paid') {
                        $this->recordUnappliedSession($invoice, $object);
                    } elseif ($invoice->isUnpaid() && $invoice->matchesPayment((int) $object->amount_subtotal, (string) $object->currency)) {
                        // Direct debit, bank transfer...: async_payment_succeeded or async_payment_failed follows days later.
                        $invoice->markPaymentInProgress((string) $object->id);
                    }

                    return response()->json(['success' => false, 'message' => 'Invoice left pending']);
                }
                $intent = \Stripe\PaymentIntent::retrieve($object->payment_intent);

                $invoice->fill(['external_id' => $intent->id, 'fees' => $intent->application_fee_amount / 100]);
                if (! $invoice->complete()) {
                    return response()->json(['success' => false, 'message' => 'Payment not applied']);
                }

                return response()->json(['success' => 'Invoice paid', 'fees' => $intent->application_fee_amount / 100]);
            }
        } catch (\UnexpectedValueException|SignatureVerificationException $e) {
            logger()->warning('Stripe webhook refused', ['reason' => $e->getMessage()]);

            return response()->json(['error' => 'Invalid webhook'], 400);
        }
    }

    private function recordUnappliedSession(Invoice $invoice, object $session): void
    {
        $invoice->recordUnappliedPayment((string) $session->payment_intent, ($session->amount_total ?? $session->amount_subtotal) / 100, (string) $session->currency, self::UUID);
    }

    // A payment recorded once stays a part, even when the rest due has become the same amount.
    private function isPartialPayment(Invoice $invoice, object $session, int $received): bool
    {
        return filled($session->payment_intent ?? null)
            && strcasecmp((string) $session->currency, (string) $invoice->currency) === 0
            && ($received < $invoice->amountInMinorUnits() || $invoice->hasPartialPayment($session->payment_intent));
    }

    public static function hasWebhookSecret(): bool
    {
        $secret = strtolower(trim((string) runtime_env('STRIPE_WEBHOOK_SECRET')));

        return $secret !== '' && $secret !== self::EXAMPLE_WEBHOOK_SECRET;
    }

    public function savedSecrets(): array
    {
        return ['private_key' => runtime_env('STRIPE_PRIVATE_KEY'), 'webhook_secret' => runtime_env('STRIPE_WEBHOOK_SECRET')];
    }

    public function saveConfig(array $data)
    {
        RuntimeEnvironment::put([
            'STRIPE_PRIVATE_KEY' => $data['private_key'],
            'STRIPE_PUBLIC_KEY' => $data['public_key'],
            'STRIPE_WEBHOOK_SECRET' => $data['webhook_secret'],
            'STRIPE_PAYMENT_TYPES' => implode(',', $data['payment_types']),
        ]);
    }

    public function validate(): array
    {
        return [
            'private_key' => 'required|string',
            'public_key' => 'required|string',
            'webhook_secret' => 'required|string|not_regex:/^\s*'.self::EXAMPLE_WEBHOOK_SECRET.'\s*$/i',
            'payment_types' => 'required|array',
        ];
    }

    public function configForm(array $context = [])
    {
        $context['options'] = ['acss_debit', 'affirm', 'paypal', 'afterpay_clearpay', 'alipay', 'au_becs_debit', 'bacs_debit', 'bancontact', 'blik', 'boleto', 'card', 'customer_balance', 'eps', 'fpx', 'giropay', 'grabpay', 'ideal', 'klarna', 'konbini', 'link', 'oxxo', 'p24', 'paynow', 'pix', 'promptpay', 'sepa_debit', 'sofort', 'us_bank_account', 'wechat_pay'];
        $context['options'] = collect($context['options'])->mapWithKeys(fn ($option) => [$option => $option])->toArray();

        return view('admin.settings.store.gateways.stripe', $context);
    }

    /**
     * @throws WrongPaymentException
     */
    private function initStripe(): StripeClient
    {
        if ($this->stripe == null) {
            $privateKey = runtime_env('STRIPE_PRIVATE_KEY');
            $publicKey = runtime_env('STRIPE_PUBLIC_KEY');
            if ($privateKey == null || $publicKey == null) {
                throw new WrongPaymentException('Stripe keys not found');
            }
            $stripe = new StripeClient($privateKey);
            Stripe::setApiKey($privateKey);
            Stripe::setApiVersion(self::VERSION);
            $this->stripe = $stripe;
        }

        return $this->stripe;
    }

    private function ownedStripeCustomers(Customer $customer): \Illuminate\Support\Collection
    {
        $customers = $this->stripe->customers->search([
            // Stripe search syntax: a backslash escapes quotes, so the email stays inside its quoted clause.
            'query' => 'email:"'.addcslashes($customer->email, '\\"').'"',
            'limit' => 100,
        ]);

        // Other Stripe customers can carry the same email: only the ones created for this account are used.
        return collect($customers->data)->filter(fn ($found) => ($found->metadata->id ?? null) === (string) $customer->id)->values();
    }

    private function getCustomerStripe(Customer $customer, bool $create = true): \Stripe\Customer
    {
        $stripeCustomer = $this->findCustomerStripe($customer, $create);
        // Remembered on the account: the search goes by email, which staff can change later.
        if ($customer->getMetadata('stripe_customer_id') !== $stripeCustomer->id) {
            $customer->attachMetadata('stripe_customer_id', $stripeCustomer->id);
        }

        return $stripeCustomer;
    }

    private function findCustomerStripe(Customer $customer, bool $create): \Stripe\Customer
    {
        $owned = $this->ownedStripeCustomers($customer)->first();
        if ($owned === null && $create) {
            return $this->stripe->customers->create([
                'email' => $customer->email,
                'name' => $customer->firstname.' '.$customer->lastname,
                'phone' => $customer->phone,
                'address' => [
                    'line1' => $customer->address,
                    'city' => $customer->city,
                    'postal_code' => $customer->zipcode,
                    'country' => $customer->country,
                ],
                'metadata' => [
                    'id' => $customer->id,
                ],
            ]);
        } else {
            if ($owned !== null) {
                return $owned;
            }
            throw new WrongPaymentException('Stripe customer not found for account '.$customer->id);
        }
    }

    private function getPaymentMethodTypes(): array
    {
        return explode(',', runtime_env('STRIPE_PAYMENT_TYPES', 'card'));
    }

    /**
     * One line per tax rate of the invoice, adding up to what is still due.
     */
    private function lineItems(Invoice $invoice, bool $taxed): array
    {
        $due = $invoice->amountInMinorUnits();
        // Stripe takes an included tax off the price of a customer it does not tax, while the invoice is due in full.
        if (! $taxed) {
            return [$this->lineItem($invoice, $due)];
        }
        $taxes = $invoice->lineTaxes();
        $shares = [];
        $natures = [];
        foreach ($invoice->items as $item) {
            $rate = (string) $item->appliedVatRate();
            $shares[$rate] = ($shares[$rate] ?? 0) + $item->netAmount() + $taxes[$item->id];
            $natures[$rate] ??= $item->serviceNature();
        }
        $shares = array_filter($shares, fn (float $share) => round($share, 2) != 0);
        // Rates that do not explain the recorded amounts would show a wrong tax on the receipt.
        if ($shares === [] || min($shares) < 0 || round(abs(array_sum($taxes) - (float) $invoice->tax), 2) > 0.01) {
            return [$this->lineItem($invoice, $due)];
        }
        $lines = [];
        $total = array_sum($shares);
        $shared = 0.0;
        foreach ($shares as $rate => $share) {
            $before = (int) round($due * $shared / $total);
            $shared += $share;
            $amount = (int) round($due * $shared / $total) - $before;
            if ($amount > 0) {
                $lines[] = $this->lineItem($invoice, $amount, (float) $rate, $natures[$rate]);
            }
        }

        return $lines;
    }

    private function lineItem(Invoice $invoice, int $amount, float $percentage = 0, ServiceNature $nature = ServiceNature::Online): array
    {
        $rate = $percentage > 0 ? $this->getStripeRate($invoice, $percentage, $nature) : null;

        return array_filter(['tax_rates' => $rate === null ? null : [$rate]]) + [
            'quantity' => 1,
            'price_data' => [
                'currency' => $invoice->currency,
                'unit_amount' => $amount,
                'product_data' => [
                    'name' => __('global.invoice').' #'.$invoice->id,
                ],
            ],
        ];
    }

    private function getStripeRate(Invoice $invoice, float $percentage, ServiceNature $nature): ?string
    {
        $recorded = $nature === ServiceNature::Online ? data_get($invoice->billing_snapshot, 'tax.country') : null;
        $country = strtoupper($recorded ?: TaxesService::resolveVatCountry($invoice->customer, $nature));
        try {
            // The amount sent is the one due, tax included: an exclusive rate would be added on top of it.
            foreach ($this->stripe->taxRates->all(['active' => true, 'inclusive' => true, 'limit' => 100]) as $rate) {
                if ($rate->country === $country && (float) $rate->percentage === $percentage && $rate->active && $rate->inclusive) {
                    return $rate->id;
                }
            }

            return $this->stripe->taxRates->create([
                'display_name' => 'TVA',
                'description' => 'VAT '.$country.' Included',
                'country' => $country,
                'percentage' => $percentage,
                'inclusive' => true,
            ])->id;
        } catch (ApiErrorException $e) {
            $this->logProviderError('getStripeRate', $e);

            return null;
        }
    }

    public function sourceForm(): string
    {
        return view('admin.settings.store.gateways.stripe-source', ['public' => runtime_env('STRIPE_PUBLIC_KEY')])->render();
    }

    public function addSource(Request $request): ?PaymentMethodSourceDTO
    {
        $valid = $request->validate([
            'stripe_token' => 'required|string',
        ]);
        try {
            $this->initStripe();
            $user = $request->user('web');
            $customer = $this->getCustomerStripe($user);
        } catch (WrongPaymentException|ApiErrorException $e) {
            throw $this->providerFailure('addSource', $e);
        }
        try {
            $paymentMethod = $this->stripe->paymentMethods->create([
                'type' => 'card',
                'card' => [
                    'token' => $valid['stripe_token'],
                ],
                'metadata' => [
                    'user_id' => $request->user()->id,
                ],
            ]);
            $this->stripe->paymentMethods->attach($paymentMethod->id, ['customer' => $customer->id]);
        } catch (ApiErrorException $e) {
            throw $this->providerFailure('addSource', $e);
        }
        if ($user->getDefaultPaymentMethod() == null) {
            $user->setDefaultPaymentMethod($paymentMethod->id);
        }

        return new PaymentMethodSourceDTO($paymentMethod->id, $paymentMethod->card->brand, $paymentMethod->card->last4, $paymentMethod->card->exp_month, $paymentMethod->card->exp_year, $user->id, 'stripe');
    }

    public function removeSource(PaymentMethodSourceDTO $sourceDTO)
    {
        try {
            $this->initStripe();
            $this->stripe->paymentMethods->detach($sourceDTO->id);
        } catch (\Exception $e) {
            throw $this->providerFailure('removeSource', $e);
        }
    }

    public function forgetCustomer(Customer $customer): void
    {
        try {
            $this->initStripe();
        } catch (WrongPaymentException) {
            return;
        }
        $remembered = $customer->getMetadata('stripe_customer_id');
        try {
            $owned = $this->ownedStripeCustomers($customer)->pluck('id')->all();
        } catch (ApiErrorException $e) {
            throw new PaymentProviderRemovalException(array_filter([$remembered]), self::errorSummary($e));
        }
        // Deleting the Stripe customer also removes its saved cards and the contact details sent with it.
        $this->removeEach([...$owned, $remembered], function (string $id) use ($owned, $customer) {
            in_array($id, $owned, true) ? $this->stripe->customers->delete($id) : $this->forgetReference($id, $customer->id);
        });
    }

    public function forgetReference(string $reference, int $customerId): void
    {
        $this->initStripe();
        try {
            $found = $this->stripe->customers->retrieve($reference);
            // A customer already deleted is returned without its metadata.
            if (($found->metadata->id ?? null) === (string) $customerId) {
                $this->stripe->customers->delete($reference);
            }
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() !== 404) {
                throw $e;
            }
        }
    }

    public function getSources(Customer $customer): array
    {
        try {
            $this->initStripe();
            $stripecustomer = $this->getCustomerStripe($customer, false);
            $sources = $this->stripe->paymentMethods->all([
                'customer' => $stripecustomer->id,
                'type' => 'card',
            ]);
        } catch (\Exception $e) {
            return [];
        }
        $cards = [];
        foreach ($sources as $source) {
            $cards[] = new PaymentMethodSourceDTO($source->id, $source->card->brand, $source->card->last4, $source->card->exp_month, $source->card->exp_year, $customer->id, 'stripe');
        }

        return $cards;
    }

    public function payInvoice(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): GatewayPayInvoiceResultDTO
    {
        try {
            $this->initStripe();
            $customerId = $this->getCustomerStripe($invoice->customer)->id;
        } catch (WrongPaymentException $e) {
            return new GatewayPayInvoiceResultDTO(false, $e->getMessage(), $invoice, $sourceDTO);
        } catch (ApiErrorException $e) {
            return new GatewayPayInvoiceResultDTO(false, $this->providerFailure('payInvoice', $e)->getMessage(), $invoice, $sourceDTO);
        }
        try {
            $intent = $this->stripe->paymentIntents->create([
                'amount' => $invoice->amountInMinorUnits(),
                'currency' => $invoice->currency,
                'customer' => $customerId,
                'description' => __('global.invoice').' #'.$invoice->id,
                'payment_method' => $sourceDTO->id,
                'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
                'confirm' => true,
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'user_id' => $invoice->customer->id,
                ],
            ]);
        } catch (\Exception $e) {
            return new GatewayPayInvoiceResultDTO(false, $this->providerFailure('payInvoice', $e)->getMessage(), $invoice, $sourceDTO);
        }
        if ($intent->status == 'succeeded') {
            $invoice->fill(['external_id' => $intent->id, 'fees' => $intent->application_fee_amount / 100]);
            $invoice->attachMetadata('used_payment_method', $sourceDTO->id);
            if (! $invoice->complete()) {
                return new GatewayPayInvoiceResultDTO(false, 'Payment taken but not applied: '.$intent->id, $invoice, $sourceDTO);
            }
        }

        return new GatewayPayInvoiceResultDTO($intent->status == 'succeeded', $intent->status, $invoice, $sourceDTO);
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        if ($invoice->external_id) {
            return 'https://dashboard.stripe.com/payments/'.$invoice->external_id;
        }

        return null;
    }
}
