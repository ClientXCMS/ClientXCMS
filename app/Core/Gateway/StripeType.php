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
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Services\Billing\SavedPaymentService;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use Illuminate\Http\Request;
use Stripe\ErrorObject;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use Stripe\StripeClient;

class StripeType extends AbstractGatewayType implements SettlesWithPaymentToCheck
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
        $customer = $this->getCustomerStripe($invoice->customer);
        // Stripe takes an included tax off the price of a customer it does not tax, while the invoice is due in full.
        $oneRate = $invoice->items->map(fn (InvoiceItem $item) => $item->appliedVatRate())->unique()->count() <= 1;
        $rate = $oneRate && $invoice->tax != 0 && ($customer->tax_exempt ?? 'none') === 'none' ? [$this->getStripeRate($invoice->customer, $invoice->items->first()?->serviceNature() ?? ServiceNature::Online)] : null;
        try {
            $session = \Stripe\Checkout\Session::create([
                'customer' => $customer->id,
                'payment_method_types' => $this->getPaymentMethodTypes(),
                'line_items' => [[
                    'quantity' => 1,
                    'tax_rates' => $rate,
                    'price_data' => [
                        'currency' => $invoice->currency,
                        'unit_amount' => $invoice->amountInMinorUnits(),
                        'product_data' => [
                            'name' => __('global.invoice').' #'.$invoice->id,
                        ],
                    ],
                ]],
                'mode' => 'payment',
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'invoice_uuid' => $invoice->uuid,
                    'shop' => (string) config('app.url'),
                    'user_id' => $invoice->customer->id,
                ],
                'success_url' => $dto->returnUri,
                'cancel_url' => $dto->cancelUri,
            ]);
        } catch (InvalidRequestException $e) {
            throw new WrongPaymentException('Payment method type is invalid. : '.$e->getMessage());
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
                env('STRIPE_WEBHOOK_SECRET')
            );
            $this->initStripe();
            if (in_array($event->type, self::CHECKOUT_EVENTS, true)) {

                $object = $event->data->object;
                $id = $object->metadata->invoice_id ?? 0;
                $invoice = Invoice::withTrashed()->find($id);
                if ($invoice == null) {
                    return response()->json(['error' => 'Invoice not found'], 400);
                }
                if (! $this->wasCreatedFor($invoice, $object)) {
                    // The address of the shop may have changed while the customer paid: staff decide.
                    if (($object->metadata->invoice_uuid ?? null) === $invoice->uuid && $object->payment_status === 'paid') {
                        $invoice->recordUnappliedPayment($object->payment_intent ?? $object->id, (int) $object->amount_total / 100, $object->currency, self::UUID);
                    }
                    logger()->warning('Stripe checkout session of another invoice', ['invoice_id' => $invoice->id, 'session' => $object->id]);

                    return response()->json(['success' => false, 'message' => 'Checkout of another invoice']);
                }
                // Webhook idempotency: Stripe retries delivery on 5xx and on
                // network drops. Combined with the atomic state transition in
                // Invoice::complete(), an early return here also avoids the
                // wasteful PaymentIntent API call on every replay.
                if ($invoice->status === Invoice::STATUS_PAID || $invoice->trashed()) {
                    if ($object->payment_status === 'paid') {
                        $invoice->recordUnappliedPayment($object->payment_intent ?? $object->id, (int) $object->amount_total / 100, $object->currency, self::UUID);
                    }

                    return response()->json(['success' => $invoice->trashed() ? 'Invoice deleted' : 'Invoice already paid']);
                }
                if ($event->type === 'checkout.session.async_payment_failed') {
                    if (! $invoice->canPay()) {
                        logger()->warning('Stripe async payment failure ignored on a closed invoice', ['invoice_id' => $invoice->id]);

                        return response()->json(['success' => false, 'message' => 'Invoice not pending']);
                    }
                    // Its history names Stripe, even when the customer opened the page of another gateway since.
                    $invoice->setRelation('gateway', $gateway)->fail();
                    $invoice->endPayment(InvoiceLog::FAILED_INVOICE, self::UUID, $object->payment_intent ?? null);

                    return response()->json(['success' => 'Invoice failed']);
                }
                if ($event->type === 'checkout.session.completed' && $object->payment_status === 'unpaid' && $object->payment_intent && $this->isDebitAccepted($object->payment_intent)) {
                    // Its result comes days after the page is closed.
                    SavedPaymentService::recordTaken($invoice, self::UUID, $object->payment_intent);
                }
                // amount_subtotal excludes the exclusive tax Stripe adds on top of unit_amount, so it is the figure sent at session creation. A lower amount_total means that an included tax was taken off.
                if ($object->payment_status !== 'paid' || ! $invoice->matchesPayment((int) $object->amount_subtotal, (string) $object->currency) || (int) $object->amount_total < (int) $object->amount_subtotal) {
                    if ($object->payment_status === 'paid') {
                        $invoice->recordMismatchedPayment($object->payment_intent ?? $object->id, (int) $object->amount_total / 100, $object->currency, self::UUID);
                    } else {
                        logger()->warning('Stripe checkout session does not settle the invoice', ['invoice_id' => $invoice->id, 'event' => $event->type, 'amount_total' => $object->amount_total, 'payment_intent' => $object->payment_intent]);
                    }

                    return response()->json(['success' => false, 'message' => 'Invoice left pending']);
                }
                $intent = \Stripe\PaymentIntent::retrieve($object->payment_intent);

                if ($invoice->canPay()) {
                    $invoice->fill(['paymethod' => self::UUID, 'external_id' => $intent->id, 'fees' => $intent->application_fee_amount / 100])->complete();
                } else {
                    $invoice->recordUnappliedPayment($intent->id, (int) $object->amount_total / 100, $object->currency, self::UUID);
                }

                return response()->json(['success' => 'Invoice paid', 'fees' => $intent->application_fee_amount / 100]);
            }
        } catch (\UnexpectedValueException|SignatureVerificationException $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /** A bank debit is processing once the customer accepts it, and can have succeeded before this event is read. Without an answer, it counts as accepted. */
    private function isDebitAccepted(string $payment): bool
    {
        return in_array(rescue(fn () => PaymentIntent::retrieve($payment)->status, PaymentIntent::STATUS_PROCESSING), [PaymentIntent::STATUS_PROCESSING, PaymentIntent::STATUS_SUCCEEDED], true);
    }

    private function wasCreatedFor(Invoice $invoice, object $session): bool
    {
        $metadata = $session->metadata;
        if (($metadata->invoice_uuid ?? null) === $invoice->uuid && ($metadata->shop ?? null) === (string) config('app.url')) {
            return true;
        }

        // A checkout opened before the update names its customer and its return address only.
        return (string) ($metadata->user_id ?? '') === (string) $invoice->customer_id
            && $this->isAddressOfShop($session->success_url ?? null, 'gateways.return', ['gateway' => self::UUID, 'invoice' => $invoice]);
    }

    public static function hasWebhookSecret(): bool
    {
        $secret = strtolower(trim((string) env('STRIPE_WEBHOOK_SECRET')));

        return $secret !== '' && $secret !== self::EXAMPLE_WEBHOOK_SECRET;
    }

    public function saveConfig(array $data)
    {
        EnvEditor::updateEnv([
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
            $privateKey = env('STRIPE_PRIVATE_KEY');
            $publicKey = env('STRIPE_PUBLIC_KEY');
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

    private function getCustomerStripe(Customer $customer, bool $create = true): \Stripe\Customer
    {
        $customers = $this->stripe->customers->search([
            'query' => 'email:'.'"'.$customer->email.'"',
        ]);
        if (empty($customers->data) && $create) {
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
            if (! empty($customers->data)) {
                return $customers->data[0];
            }
            throw new WrongPaymentException(sprintf('Customer not found for %s', $customer->email));
        }
    }

    private function getPaymentMethodTypes(): array
    {
        return explode(',', env('STRIPE_PAYMENT_TYPES', 'card'));
    }

    private function getStripeRate(Customer $customer, ServiceNature $nature): ?string
    {
        try {
            $this->initStripe();
            $rates = $this->stripe->taxRates->all();
        } catch (WrongPaymentException|ApiErrorException $e) {
            logger()->error($e->getMessage());

            return null;
        }
        $country = TaxesService::resolveVatCountry($customer, $nature);
        $percentage = TaxesService::getVatPercent(null, $customer, $nature);
        foreach ($rates as $rate) {
            if ($rate->country == $country && $rate->percentage == $percentage && $rate->active && $rate->inclusive) {
                return $rate->id;
            }
        }

        return $this->stripe->taxRates->create([
            'display_name' => 'TVA',
            'description' => 'VAT '.$country.' Included',
            'country' => $country,
            'percentage' => $percentage,
            // The amount sent is the total of the invoice: an exclusive rate would be added on top of it.
            'inclusive' => true,
        ])->id;
    }

    public function sourceForm(): string
    {
        return view('admin.settings.store.gateways.stripe-source', ['public' => env('STRIPE_PUBLIC_KEY')])->render();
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
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());

            return null;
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
        } catch (ApiErrorException $e) {
            return null;
        }
        $this->stripe->paymentMethods->attach(
            $paymentMethod->id,
            ['customer' => $customer->id]
        );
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
            logger()->error($e->getMessage());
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
            $intent = $this->intentToFollow($invoice) ?? $this->charge($invoice, $sourceDTO);
        } catch (\Exception $e) {
            return new GatewayPayInvoiceResultDTO(false, $e->getMessage(), $invoice, $sourceDTO);
        }
        if ($intent->status === 'processing') {
            $result = SavedPaymentService::inProgress($invoice, $sourceDTO, $intent->id);
        } elseif ($intent->status === 'succeeded' && ($this->refunded($intent) > 0 || ! $invoice->matchesPayment((int) $intent->amount, (string) $intent->currency))) {
            $invoice->recordMismatchedPayment($intent->id, ($intent->amount - $this->refunded($intent)) / 100, $intent->currency, self::UUID);
            $result = new GatewayPayInvoiceResultDTO(false, __('store.checkout.wrong_payment'), $invoice, $sourceDTO);
        } else {
            [$paid, $message] = [false, $intent->status];
            if ($intent->status === 'succeeded') {
                $invoice->attachMetadata('used_payment_method', $sourceDTO->id);
                $paid = $invoice->fill(['paymethod' => self::UUID, 'external_id' => $intent->id, 'fees' => $intent->application_fee_amount / 100])->complete();
                $message = $paid ? $message : __('store.checkout.wrong_payment');
            }
            $result = new GatewayPayInvoiceResultDTO($paid, $message, $invoice, $sourceDTO);
        }
        SavedPaymentService::answered($invoice, self::UUID);

        return $result;
    }

    /** What Stripe took for this invoice without settling it: a payment in progress, or one whose answer was lost. */
    private function intentToFollow(Invoice $invoice): ?PaymentIntent
    {
        $intent = null;
        // Asked last: the payment that its history names is an earlier one.
        if ($attempt = SavedPaymentService::unansweredAttempt($invoice, self::UUID)) {
            $customerId = SavedPaymentService::accountOfAttempt($attempt) ?? $this->getCustomerStripe($invoice->customer)->id;
            $since = intdiv((int) $attempt, 1000) - 60;
            $intent = collect($this->known(fn () => $this->stripe->paymentIntents->all(['customer' => $customerId, 'created' => ['gte' => $since], 'limit' => 100, 'expand' => ['data.latest_charge']])->data))
                ->first(fn (PaymentIntent $intent) => ($intent->metadata->invoice_uuid ?? null) === $invoice->uuid && ($intent->metadata->attempt ?? null) === $attempt);
        }
        if ($intent === null && $payment = SavedPaymentService::paymentToFollow($invoice, self::UUID)) {
            $intent = $this->known(fn () => $this->stripe->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']]));
        }

        if ($intent && ($invoice->alreadyCounted(self::UUID, $intent->id) || $this->refunded($intent) >= $intent->amount)) {
            SavedPaymentService::answered($invoice, self::UUID);

            return null;
        }

        return $intent && in_array($intent->status, ['processing', 'succeeded'], true) ? $intent : null;
    }

    /** Null for what this Stripe account does not know, after a change of key for instance. */
    private function known(\Closure $read): mixed
    {
        return rescue($read, fn ($e) => $e instanceof InvalidRequestException && $e->getStripeCode() === ErrorObject::CODE_RESOURCE_MISSING ? null : throw $e, false);
    }

    /** In minor units. The status of a payment stays the same once the shop gave it back. */
    private function refunded(PaymentIntent $intent): int
    {
        return (int) ($intent->latest_charge->amount_refunded ?? 0);
    }

    private function charge(Invoice $invoice, PaymentMethodSourceDTO $sourceDTO): PaymentIntent
    {
        $customerId = $this->getCustomerStripe($sourceDTO->customer())->id;
        $attempt = SavedPaymentService::attempt($invoice, self::UUID, account: $customerId);
        try {
            return $this->stripe->paymentIntents->create([
                'amount' => $invoice->amountInMinorUnits(),
                'currency' => $invoice->currency,
                'customer' => $customerId,
                'description' => __('global.invoice').' #'.$invoice->id,
                'payment_method' => $sourceDTO->id,
                'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
                'confirm' => true,
                'metadata' => [
                    'invoice_id' => $invoice->id,
                    'invoice_uuid' => $invoice->uuid,
                    'user_id' => $invoice->customer->id,
                    'attempt' => $attempt,
                ],
            ], ['idempotency_key' => 'invoice-'.$invoice->uuid.'-'.$attempt]);
        } catch (CardException|InvalidRequestException $e) {
            SavedPaymentService::answered($invoice, self::UUID);
            throw $e;
        }
    }

    public function getPaymentDetailsUrl(Invoice $invoice): ?string
    {
        if ($invoice->external_id) {
            return 'https://dashboard.stripe.com/payments/'.$invoice->external_id;
        }

        return null;
    }
}
