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

namespace App\Services\Billing;

use App\Addons\Freetrial\DTO\FreetrialDTO;
use App\Addons\Freetrial\Models\FreetrialConfig;
use App\Contracts\Store\ProductTypeInterface;
use App\DTO\Admin\Invoice\AddProductToInvoiceDTO;
use App\DTO\Store\ConfigOptionDTO;
use App\DTO\Store\ProductPriceDTO;
use App\DTO\Store\UpgradeDTO;
use App\Events\Core\Invoice\InvoiceCreated;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Coupon;
use App\Models\Store\Product;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use App\Services\Store\RecurringService;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class InvoiceService
{
    const PRO_FORMA = 'proforma';

    const INVOICE = 'invoice';

    const APPEND_SERVICE = 'append_service';

    const CREATE_INVOICE = 'create_invoice';

    public static function createInvoiceFromBasket(Basket $basket, Gateway $gateway): Invoice
    {
        [$invoice, $created] = DB::transaction(function () use ($basket, $gateway) {
            // The coupon lock must be the first read: InnoDB freezes the transaction snapshot at its first consistent read.
            $coupon = $basket->coupon_id !== null ? Coupon::whereKey($basket->coupon_id)->lockForUpdate()->first() : null;
            $basket->refreshLocked();
            if ($basket->rows->isEmpty()) {
                $ordered = $basket->invoice();
                // Nothing left to order, unless a request sent at the same time has just been paid.
                if ($ordered?->status !== Invoice::STATUS_PAID) {
                    throw new WrongPaymentException(__('store.basket.empty'));
                }

                return [$ordered, false];
            }
            if ($basket->coupon_id !== null && ($coupon?->id !== $basket->coupon_id || ! $coupon->isValid($basket, false))) {
                $basket->coupon_id = null;
                $basket->save();
            }
            $basket->refresh();

            return TaxesService::withCustomer(Customer::find($basket->user_id), fn () => self::saveInvoiceFromBasket($basket, $gateway));
        });
        if ($created) {
            event(new InvoiceCreated($invoice));
        }

        return $invoice;
    }

    private static function saveInvoiceFromBasket(Basket $basket, Gateway $gateway): array
    {
        $currency = $basket->items->first()->currency;
        $previous = $basket->invoice();
        if (Invoice::isPaymentTakenFor($basket)) {
            throw new WrongPaymentException(__('store.basket.payment_under_way'));
        }
        // A closed or paid invoice stays as it is: this is another order.
        if ($previous?->canPay()) {
            $issued = $previous->isElectronicallyLocked();
            $unchanged = $issued || ($previous->status === Invoice::STATUS_PENDING && (int) $previous->customer_id === (int) $basket->user_id);
            if ($unchanged && $previous->isMadeFrom($basket)) {
                $previous->update(['paymethod' => $gateway->uuid]);
                if (! $issued) {
                    $previous->update(['due_date' => now()->addDays(7)]);
                    $previous->recalculate();
                }
                $previous->rememberBasket($basket);

                return [$previous, false];
            }
            // The one being paid keeps its lines, and the order is another invoice.
            if (! $issued && ! $previous->isBeingPaid()) {
                if ($previous->external_id !== null) {
                    logger()->info('The rebuilt invoice no longer waits for this payment', ['invoice_id' => $previous->id, 'payment' => $previous->external_id]);
                }
                $previous->update([
                    'customer_id' => $basket->user_id,
                    'due_date' => now()->addDays(7),
                    'currency' => $currency,
                    'status' => 'pending',
                    'notes' => "Created from basket #{$basket->id}",
                    'paymethod' => $gateway->uuid,
                    'external_id' => null,
                ]);
                $previous->items()->delete();
                self::createInvoiceItemsFromBasket($basket, $previous);
                $previous->rememberBasket($basket);

                return [$previous, true];
            }
        }
        $days = setting('remove_pending_invoice', 0) != 0 ? setting('remove_pending_invoice') : 7;
        $invoice = Invoice::create([
            'customer_id' => $basket->user_id,
            'due_date' => now()->addDays($days),
            'currency' => $currency,
            'status' => 'pending',
            'notes' => "Created from basket #{$basket->id}",
            'paymethod' => $gateway->uuid,
            'invoice_number' => Invoice::generateInvoiceNumber(),
        ]);
        self::createInvoiceItemsFromBasket($basket, $invoice);
        $basket->attachMetadata('invoice', $invoice->id);
        $invoice->rememberBasket($basket);
        if ($previous?->canPay() && $previous->canBeReplaced()) {
            $previous->closeOrderReplacedBy($invoice);
        }

        return [$invoice, true];
    }

    public static function createServicesFromInvoiceItem(Invoice $invoice, InvoiceItem $item): array
    {
        // Read before the transaction, which must only see what is stored once it holds the line.
        $known = $item->getMetadata('services');

        // All the services of a line or none: a delivery that fails is tried again without leaving a service behind.
        return DB::transaction(function () use ($invoice, $item, $known) {
            $stored = $item->holdServices();
            if ($stored !== null && $stored !== $known) {
                // Another delivery of this line created them meanwhile.
                return Service::whereKey(explode(',', $stored))->orderBy('id')->get()->all();
            }

            return self::servicesFromInvoiceItem($invoice, $item);
        });
    }

    private static function servicesFromInvoiceItem(Invoice $invoice, InvoiceItem $item): array
    {
        if (! in_array($item->type, ['service', 'free_trial', ProductTypeInterface::DOMAIN])) {
            return [];
        }
        $product = $item->relatedType();

        if ($item->type == 'free_trial' && class_exists(FreetrialConfig::class)) {
            /** @var FreetrialDTO $free_trial */
            $free_trial = $item->relatedType();
            /** @var Product $product */
            $product = $free_trial->getConfig()->product;
            $trial_ends_at = $free_trial->getConfig()->endDate();
            if ($product == null) {
                throw new \Exception('Product not found for free trial');
            }
        } else {
            $trial_ends_at = null;
        }
        $expiresAt = app(RecurringService::class)->addFromNow($item->billing());
        if ($item->billing() == 'onetime') {
            $next = null;
        } else {
            if ($trial_ends_at != null) {
                $next = $trial_ends_at;
                $expiresAt = $trial_ends_at;
            } else {
                $next = app(RecurringService::class)->addFromNow($item->billing())->subDays(setting('core.services.days_before_creation_renewal_invoice'));
            }
        }
        if ($product == null) {
            throw new \Exception('Product not found');
        }
        if ($product->productType()->server() != null) {
            $server = $product->productType()->server()->findServer($product);
            if ($item->type === ProductTypeInterface::DOMAIN && ! empty($item->data['tld'])) {
                $tldServer = array_key_exists('domain_server_id', $item->data)
                    ? Server::find($item->data['domain_server_id'])
                    : \App\Models\Store\DomainTld::where('extension', $item->data['tld'])->first()?->server;
                if ($tldServer !== null) {
                    $server = $tldServer;
                }
            }
            if ($item->configoptions()->where('key', 'server_id')->first() != null) {
                $server = Server::find($item->configoptions()->where('key', 'server_id')->first()->value);
            }
            if ($server != null) {
                $server = $server->id;
            } else {
                $server = null;
            }
        } else {
            $server = null;
        }
        $servicesIds = [];
        $services = [];
        // A line paid again after its invoice was closed keeps its services: only those that have ended are replaced.
        $known = $item->getMetadata('services');
        $kept = $known === null ? collect() : Service::whereKey(explode(',', $known))->where('customer_id', $invoice->customer_id)->orderBy('id')->get()->reject->isTerminated();
        foreach ($kept as $service) {
            if ($service->isPending()) {
                $service->update(['expires_at' => $expiresAt, 'trial_ends_at' => $trial_ends_at]);
                // Closing the invoice removed the period of the first payment.
                if ($service->serviceRenewals()->where('status', ServiceRenewals::STATUS_PENDING)->doesntExist()) {
                    self::recordFirstPeriod($service, $invoice, $expiresAt, $next);
                }
            }
            $servicesIds[] = $service->id;
            $services[] = $service;
        }
        for ($i = $kept->count(); $i < $item->quantity; $i++) {
            $service = Service::create([
                'customer_id' => $invoice->customer_id,
                'type' => $product->productType()->uuid(),
                'status' => 'pending',
                'name' => $item->data['domain'] ?? $product->trans('name'),
                'billing' => $item->billing(),
                'product_id' => $product->id,
                'server_id' => $server,
                'invoice_id' => null,
                'expires_at' => $expiresAt,
                'data' => is_array($item->data) ? Arr::except($item->data, ServiceNature::KEY) : $item->data,
                'currency' => $invoice->currency,
                'trial_ends_at' => $trial_ends_at,
                'max_renewals' => $product->hasMetadata('max_renewals') ? (int) $product->getMetadata('max_renewals') : null,
            ]);
            $description = '';
            /** @var InvoiceItem $_item */
            foreach ($item->configoptions() as $_item) {
                $configOption = $service->configoptions()->create([
                    'config_option_id' => $_item->related_id,
                    'key' => $_item->data['key'],
                    'value' => $_item->data['value'],
                    'quantity' => $_item->quantity,
                    // The recurring option of a trial ends with the trial as delivered, to be renewed and invoiced with it.
                    'expires_at' => $_item->data['expires_at'] != null ? ($trial_ends_at ?? Carbon::createFromFormat('d-m-y H:i', $_item->data['expires_at'])) : null,
                ]);
                $description .= $_item->description.' | ';
                $pricing = $_item->relatedType()->getPricing();
                if ($pricing != null) {
                    $pricing->replicate()->fill([
                        'related_id' => $configOption->id,
                        'related_type' => 'config_options_service',
                    ])->save();
                    DB::afterCommit(fn () => PricingService::forgot());
                }
            }
            if (! empty($description)) {
                $service->description = $description;
                $service->save();
            }
            if ($item->getDiscount(false)) {
                $service->attachMetadata('coupon_id', $item->couponId());
            }
            if ($item->type == 'free_trial') {
                $service->attachMetadata('free_trial_config', $free_trial->getConfig()->id);
                $service->attachMetadata('free_trial_type', $free_trial->getConfig()->type);
            }
            $servicesIds[] = $service->id;
            $services[] = $service;
            self::recordFirstPeriod($service, $invoice, $expiresAt, $next);
        }

        $item->attachMetadata('services', implode(',', $servicesIds));

        return $services;
    }

    private static function recordFirstPeriod(Service $service, Invoice $invoice, ?\DateTimeInterface $end, ?\DateTimeInterface $next): void
    {
        ServiceRenewals::insert([
            'service_id' => $service->id,
            'invoice_id' => $invoice->id,
            'start_date' => Carbon::now(),
            'end_date' => $end,
            'first_period' => true,
            'next_billing_on' => $next,
            'created_at' => Carbon::now(),
            'period' => 1,
            'status' => ServiceRenewals::STATUS_PENDING,
        ]);
    }

    /**
     * @throws \Exception
     */
    public static function createInvoiceFromUpgrade(Service $service, Product $newProduct)
    {
        // All or nothing: a failure leaves no half-built invoice to pay.
        $invoice = DB::transaction(function () use ($service, $newProduct) {
            Service::query()->whereKey($service->id)->lockForUpdate()->first();
            $service->refresh();
            self::refuseAnotherUpgradeOf($service);
            $dto = new UpgradeDTO($service);
            if (! $dto->isChargeable($newProduct)) {
                throw new WrongPaymentException(__('client.alerts.service_upgrade_not_allowed'));
            }
            $upgrade = $dto->createUpgrade($newProduct);
            $days = setting('remove_pending_invoice', 0) != 0 ? setting('remove_pending_invoice') : 7;
            $invoice = Invoice::create([
                'customer_id' => $service->customer_id,
                'due_date' => now()->addDays($days),
                'currency' => $service->currency,
                'status' => 'pending',
                'invoice_number' => Invoice::generateInvoiceNumber(),
                'notes' => "Upgrade service #{$service->id} ({$service->name}) to {$newProduct->name}",
            ]);
            $cycle = ServiceService::cycleBilledWithUpgrade($service, $newProduct);
            if ($cycle !== null) {
                self::appendServiceOnExistingInvoice($service, $invoice, $cycle, $newProduct->getPriceByCurrency($service->currency, $cycle), $newProduct->serviceNature());
            }
            $invoice->items()->create([
                'invoice_id' => $invoice->id,
            ] + $dto->toInvoiceItem($newProduct, $upgrade));
            $upgrade->update(['invoice_id' => $invoice->id]);
            // The renewal line above loaded the items: reload them so the upgrade line is counted.
            $invoice->unsetRelation('items');
            $invoice->recalculate();
            ServiceService::closeInvoicesReplacedBy($service, $invoice);

            return $invoice;
        }, Invoice::SETTLEMENT_ATTEMPTS);
        event(new InvoiceCreated($invoice));

        return $invoice;
    }

    /** The price of an upgrade starts from the product of the service, which an upgrade paid, or whose payment was taken, is about to change. */
    public static function refuseAnotherUpgradeOf(Service $service): void
    {
        if ($service->awaitedUpgrade() !== null || ServiceService::hasUpgradeWithPaymentTaken($service)) {
            throw new WrongPaymentException(__('client.alerts.service_upgrade_awaited'));
        }
    }

    /** A draft becomes payable: it takes the place of the invoices still to pay for the same period or the same service to upgrade. */
    public static function validateDraft(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            $ids = $invoice->items()->where('type', 'renewal')->pluck('related_id')
                ->merge(Upgrade::whereIn('id', $invoice->items()->where('type', 'upgrade')->select('related_id'))->pluck('service_id'));
            $services = Service::whereKey($ids->unique())->orderBy('id')->lockForUpdate()->get();
            $invoice->status = Invoice::STATUS_PENDING;
            $invoice->save();
            $services->each(fn (Service $service) => ServiceService::closeInvoicesReplacedBy($service, $invoice));
        });
        event(new InvoiceCreated($invoice));
    }

    /** @param  \Closure(Invoice): void|null  $beforeIssue  what the invoice must carry before it is issued and sent */
    public static function createInvoiceFromService(Service $service, ?string $billing = null, ?\Closure $beforeIssue = null)
    {
        // Validate domain tariffs before creating an invoice, including scheduled renewals.
        if ($service->type === \App\Contracts\Store\ProductTypeInterface::DOMAIN) {
            $service->getBillingPrice($billing ?? $service->billing);
        }
        $currency = $service->currency;
        $months = app(RecurringService::class)->get($billing ?? $service->billing)['months'];
        $days = setting('remove_pending_invoice', 0) != 0 ? setting('remove_pending_invoice') : 7;
        $months_label = "{$months} ".__('recurring.month');
        if ($months == 0.5) {
            $months_label = '1 '.__('recurring.week');
        }
        $service_label = sprintf('%s #%d (%s)', $service->product ? $service->product->trans('name').' ' : '', $service->uuid, $service->name);
        $description = __('client.invoices.renewal_description', ['month_label' => $months_label, 'service_label' => $service_label]);
        $invoice = DB::transaction(function () use ($service, $billing, $days, $currency, $description, $beforeIssue) {
            $invoice = Invoice::create([
                'customer_id' => $service->customer_id,
                'due_date' => now()->addDays($days),
                'currency' => $currency,
                'invoice_number' => Invoice::generateInvoiceNumber(),
                'notes' => $description,
            ]);
            self::appendServiceOnExistingInvoice($service, $invoice, $billing ?? $service->billing);
            $beforeIssue && $beforeIssue($invoice);

            return $invoice;
        });
        event(new InvoiceCreated($invoice));

        return $invoice;
    }

    public static function createInvoiceFromProduct(Customer $customer, Product $product, string $billing, string $currency, array $data = [])
    {
        $price = $product->type === ProductTypeInterface::DOMAIN
            ? (! empty($data['tld']) ? app(\App\Services\Domain\DomainPricingService::class)->priceFor($data['tld'], $currency, $billing) : null)
            : $product->getPriceByCurrency($currency, $billing);
        if ($price === null) {
            throw new \UnexpectedValueException('No exact domain price is available for this invoice.');
        }
        $price = $price->forCustomer($customer);
        $invoice = Invoice::create([
            'customer_id' => $customer->id,
            'due_date' => now()->addDays(7),
            'currency' => $currency,
            'status' => 'pending',
            'invoice_number' => Invoice::generateInvoiceNumber(),
            'notes' => "Created from product #{$product->id} ({$product->name})",
        ]);
        $current = Carbon::now();
        $expiresAt = app(RecurringService::class)->addFrom(clone $current, $billing);
        $name = "{$product->trans('name')} ({$current->format('d/m/y')} - {$expiresAt->format('d/m/y')})";
        $invoiceItem = $invoice->items()->create([
            'invoice_id' => $invoice->id,
            'name' => $name,
            'description' => 'Created from basket item',
            'quantity' => 1,
            'unit_price_ht' => $price->priceHT(),
            'unit_price_ttc' => $price->priceTTC(),
            'unit_setup_ht' => $price->setupHT(),
            'unit_setup_ttc' => $price->setupTTC(),
            'total' => $price->priceTTC(),
            'tax' => $price->taxAmount(),
            'type' => $product->productType()->type(),
            'related_id' => $product->id,
            'data' => $data,
        ]);
        $invoice->recalculate();
        event(new InvoiceCreated($invoice));

        return $invoice;
    }

    public static function createFreshInvoice(int $customerId, string $currency, string $note, array $discount = []): Invoice
    {
        $invoice = Invoice::create([
            'customer_id' => $customerId,
            'status' => Invoice::STATUS_DRAFT,
            'currency' => $currency,
            'due_date' => now()->addDays(30)->format('Y-m-d'),
            'discount' => $discount,
            'invoice_number' => Invoice::generateInvoiceNumber(),
            'notes' => $note,
        ]);
        event(new InvoiceCreated($invoice));

        return $invoice;
    }

    public static function appendServiceOnExistingInvoice(Service $service, Invoice $invoice, ?string $billing = null, ?ProductPriceDTO $price = null, ?ServiceNature $nature = null)
    {
        if ($invoice->isElectronicallyLocked()) {
            throw new \LogicException('An issued invoice is immutable; create a credit note instead.');
        }
        if ($service->isIncludedInPack()) {
            throw new WrongPaymentException(__('provisioning.admin.services.renewals.included_in_pack'));
        }
        // Only an upgrade gives its own price: the period it bills stays optional until it is paid.
        $status = $price === null ? ServiceRenewals::STATUS_PENDING : ServiceRenewals::STATUS_WITH_UPGRADE;
        // The renewal line and its row go together: without the row, the total of the invoice is never computed.
        DB::transaction(fn () => TaxesService::withCustomer($invoice->customer, fn () => self::writeRenewalLines($service, $invoice, $billing, $price?->forCustomer($invoice->customer), $nature, $status)));
    }

    private static function writeRenewalLines(Service $service, Invoice $invoice, ?string $billing, ?ProductPriceDTO $price, ?ServiceNature $nature, string $status): void
    {
        $data = $nature?->writeOn([]) ?? [];
        if (! $price) {
            self::warnAboutABorrowedPrice($service, $billing ?? $service->billing);
        }
        $price = $price ? $service->discounted($price->price_ht) : self::renewalPrice($service, $billing ?? $service->billing);
        $months = $billing ? app(RecurringService::class)->get($billing)['months'] : $service->recurring()['months'];
        $current = $service->expires_at->format('d/m/y');
        $expiresAt = app(RecurringService::class)->addFrom($service->expires_at, $billing ?? $service->billing);
        $nextBilling = app(RecurringService::class)->addFrom($expiresAt, $billing ?? $service->billing)->subDays(setting('core.services.days_before_creation_renewal_invoice'));
        $months_label = "{$months} ".__('recurring.month');
        if ($months == 0.5) {
            $months_label = '1 '.__('recurring.week');
        }
        $service_label = sprintf('%s #%d (%s)', $service->product ? $service->product->trans('name').' ' : '', $service->uuid, $service->name);
        $description = __('client.invoices.renewal_description', ['month_label' => $months_label, 'service_label' => $service_label]);
        $item = $invoice->items()->create([
            'invoice_id' => $invoice->id,
            'name' => $service->getInvoiceName($billing ?? $service->billing),
            'description' => $description.($service->description != null ? ' | '.$service->description : ''),
            'quantity' => 1,
            'unit_price_ttc' => TaxesService::getPriceWithVat($price, null, $invoice->customer, $nature ?? $service->serviceNature()),
            'unit_price_ht' => $price,
            'unit_setup_ttc' => 0,
            'unit_setup_ht' => 0,
            'type' => 'renewal',
            'related_id' => $service->id,
            'data' => ['months' => $months, 'billing' => $billing ?? $service->billing] + $data,
        ]);

        foreach ($service->configoptions as $configoption) {
            $dto = new ConfigOptionDTO($configoption->option, $configoption->value, $configoption->expires_at, false);
            if ($dto->needRenewal($service)) {
                self::createConfigOptionItem($configoption, $item, $billing ?? $service->billing, $service->currency);
            }
        }
        ServiceRenewals::settleRenewedFor($service);
        ServiceRenewals::insert([
            'service_id' => $service->id,
            'invoice_id' => $invoice->id,
            'start_date' => $current,
            'end_date' => $expiresAt,
            'period' => $service->getAttribute('renewals') + 1,
            'next_billing_on' => $nextBilling,
            'created_at' => Carbon::now(),
            'status' => $status,
        ]);
        $invoice->unsetRelation('items');
        $invoice->recalculate();
        $invoice->refresh();
    }

    /** The price of a period of this service, tax excluded, less the discount it keeps. */
    private static function renewalPrice(Service $service, string $billing): float
    {
        return (float) ($service->discountAmount() ?: $service->getBillingPrice($billing)->price_ht);
    }

    /** True when the service would be renewed today at another price than the one of this line. */
    public static function isRenewalPriceOutdated(Service $service, InvoiceItem $line): bool
    {
        $customer = $line->invoice->customer;

        return TaxesService::withCustomer($customer, function () use ($service, $line, $customer) {
            $price = self::renewalPrice($service, ServiceService::billedCycle($line, $service));

            return round($price - $line->unit_price_ht, 2) != 0
                || round(TaxesService::getPriceWithVat($price, null, $customer, $service->serviceNature()) - $line->unit_price_ttc, 2) != 0;
        });
    }

    // Refusing would leave the customer without a renewal invoice, then without a service: staff add the missing price.
    private static function warnAboutABorrowedPrice(Service $service, string $billing): void
    {
        $price = $service->getBillingPrice($billing);
        if (! in_array($price->recurring, [$billing, 'onetime'], true) && ! $price->isFree()) {
            logger()->warning('Service renewed at the price of another billing cycle: no price is set for its own', ['service_id' => $service->id, 'billing' => $billing]);
        }
    }

    public static function appendProductOnExistingInvoice(AddProductToInvoiceDTO $dto)
    {
        $dto->invoice->items()->create($dto->toArray());
        $dto->invoice->recalculate();
    }

    public static function getBillingType()
    {
        if (setting('billing_mode') == 'invoice') {
            return self::INVOICE;
        }

        return self::PRO_FORMA;
    }

    private static function formatItemname(BasketRow $item): string
    {
        $product = $item->product;
        if ($product == null) {
            return $item->name();
        }
        if ($item->billing == 'onetime') {
            return $product->name;
        }
        $current = Carbon::now();
        $expiresAt = app(RecurringService::class)->addFrom(clone $current, $item->billing);

        return "{$product->trans('name')} ({$current->format('d/m/y')} - {$expiresAt->format('d/m/y')})";
    }

    private static function createInvoiceItemsFromBasket(Basket $basket, Invoice $invoice)
    {
        $basket->items->each(function (BasketRow $item) use ($invoice) {
            $price_ht = $item->recurringPaymentWithoutCouponWithoutOptions(false) + $item->onetimePaymentWithoutCouponWithoutOptions(false);
            $setup_ht = $item->setupWithoutCouponWithoutOptions(false);
            $nature = $item->product->serviceNature();
            $invoiceItem = $invoice->items()->create([
                'invoice_id' => $invoice->id,
                'name' => self::formatItemname($item),
                'description' => $item->product ? $item->product->formattedDescription() : 'Created from basket item',
                'quantity' => $item->quantity,
                'unit_price_ht' => $price_ht,
                'unit_price_ttc' => TaxesService::getPriceWithVat($price_ht, null, $invoice->customer, $nature),
                'unit_setup_ht' => $setup_ht,
                'unit_setup_ttc' => TaxesService::getPriceWithVat($setup_ht, null, $invoice->customer, $nature),
                'total' => $item->total(),
                'tax' => $item->tax(),
                'type' => $item->product->productType()->type(),
                'related_id' => $item->product->id,
                'data' => $item->data,
                'discount' => $item->getDiscountArray(),
            ]);
            $billing = $item->billing;
            $currency = $invoice->currency;
            /** @var \App\DTO\Store\ConfigOptionDTO $option */
            foreach ($item->getOptions() as $option) {
                self::createConfigOptionItem($option, $invoiceItem, $billing, $currency);
            }
        });
        $invoice->unsetRelation('items');
        $invoice->recalculate();
    }

    private static function createConfigOptionItem(ConfigOptionDTO|ConfigOptionService $option, \Illuminate\Database\Eloquent\Model $invoiceItem, string $billing, string $currency)
    {
        $nature = $invoiceItem->serviceNature();
        if ($option instanceof ConfigOptionService) {
            $type = 'config_option_service';
            $typeId = $option->id;
            $price = $option->getPriceByCurrency($currency, $billing)->forNature($nature)->price;
            $setup = 0;

            $option = new ConfigOptionDTO($option->option, $option->value, $option->expires_at, false, $nature);
        } else {
            $type = 'config_option';
            $typeId = $option->option->id;
            $price = $option->recurringPayment($currency, $billing, false) + $option->onetimePayment($currency, $billing, false);
            $setup = $option->setup($currency, $billing, false);
        }
        $invoiceItem->invoice->items()->create([
            'invoice_id' => $invoiceItem->invoice->id,
            'name' => $option->getBillingName($currency, $billing),
            'description' => $option->getBillingDescription(),
            'quantity' => $option->quantity(),
            'unit_price_ht' => $price,
            'unit_price_ttc' => TaxesService::getPriceWithVat($price, null, $invoiceItem->invoice->customer, $nature),
            'unit_setup_ht' => $setup,
            'unit_setup_ttc' => TaxesService::getPriceWithVat($setup, null, $invoiceItem->invoice->customer, $nature),
            'total' => $option->total($currency, $billing),
            'tax' => $option->tax($currency, $billing),
            'type' => $type,
            'related_id' => $typeId,
            'data' => $option->data($currency, $billing),
            'parent_id' => $invoiceItem->id,
        ]);
    }
}
