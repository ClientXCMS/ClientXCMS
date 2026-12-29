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

namespace App\Models\Provisioning;

use App\Abstracts\SupportRelateItemTrait;
use App\Casts\TransferCodeDataCast;
use App\Contracts\Notifications\HasNotifiableVariablesInterface;
use App\Contracts\Notifications\ProvidesMailData;
use App\Contracts\Store\ProductTypeInterface;
use App\Core\NoneProductType;
use App\DTO\Store\ConfigOptionDTO;
use App\DTO\Store\ProductPriceDTO;
use App\DTO\Store\UpgradeDTO;
use App\Exceptions\MissingRenewalPriceException;
use App\Exceptions\WrongPaymentException;
use App\Mail\Service\NotifyExpirationEmail;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Traits\PricingInteractTrait;
use App\Models\Billing\Upgrade;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Coupon;
use App\Models\Store\DomainTld;
use App\Models\Store\Pricing;
use App\Models\Store\Product;
use App\Models\Traits\EncryptsTransferCode;
use App\Models\Traits\HasMetadata;
use App\Models\Traits\HidesSecretData;
use App\Models\Traits\Loggable;
use App\Services\Domain\DomainPricingService;
use App\Services\Store\PricingService;
use App\Services\Store\RecurringService;
use App\Services\Store\ServiceNature;
use App\Support\ServerMessage;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * @OA\Schema (
 *      schema="ProvisioningService",
 *     title="Service",
 *     description="service model"
 * )
 *
 * @property int $id
 * @property int $customer_id
 * @property string $uuid
 * @property string $name
 * @property string $type
 * @property string $billing
 * @property int $server_id
 * @property int $product_id
 * @property int|null $pack_id
 * @property int $invoice_id
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon $suspended_at
 * @property Carbon $cancelled_at
 * @property string $cancelled_reason
 * @property string $notes
 * @property string $delivery_errors
 * @property int $delivery_attempts
 * @property int $renewals
 * @property Carbon $trial_ends_at
 * @property int $max_renewals
 * @property array $data
 * @property string $currency
 * @property string $suspend_reason
 * @property bool $is_cancelled
 * @property bool|null $holds_stock
 * @property string $description
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read \App\Models\Billing\Invoice $invoice
 * @property-read \App\Models\Account\Customer $customer
 * @property-read \App\Models\Provisioning\Server $server
 * @property-read \App\Models\Store\Product $product
 * @property-read \App\Models\Billing\Subscription $subscription
 * @property-read \App\Models\Provisioning\ServiceRenewals $serviceRenewals
 * @property-read \App\Models\Provisioning\ConfigOptionService $configoptions
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read int|null $configoptions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Metadata> $metadata
 * @property-read int|null $metadata_count
 * @property-read int|null $service_renewals_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Upgrade> $upgrades
 * @property-read int|null $upgrades_count
 *
 * @method static \Database\Factories\Provisioning\ServiceFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereBilling($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereCancelledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereCancelledReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereCustomerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereData($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereDeliveryAttempts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereDeliveryErrors($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereInvoiceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereIsCancelled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereMaxRenewals($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereRenewals($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereServerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereSuspendReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereSuspendedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereTrialEndsAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereUuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Service extends Model implements HasNotifiableVariablesInterface, ProvidesMailData
{
    use EncryptsTransferCode, HasFactory, HasMetadata, HidesSecretData, Loggable, SoftDeletes, SupportRelateItemTrait, Traits\HoldsStockTrait, Traits\ServerTypeTrait;
    use PricingInteractTrait {
        pricingAvailable as private traitPricingAvailable;
        getPriceByCurrency as private traitGetPriceByCurrency;
        hasBilling as private traitHasBilling;
        hasPricesForCurrency as private traitHasPricesForCurrency;
    }

    const STATUS_ACTIVE = 'active';

    const STATUS_SUSPENDED = 'suspended';

    /** Metadata: paid service that the module could not open again yet, see services:unsuspend-paid. */
    const UNSUSPENSION_DUE = 'unsuspension_due';

    /** Suspension reason stored by services:expire (a translation key, translated on display). */
    const SUSPEND_REASON_EXPIRED = 'client.alerts.suspended_reason_expired';

    /** Suspension reasons stored when the customer is banned or suspended, lifted by its reactivation only. */
    const SUSPEND_REASON_CUSTOMER_BANNED = 'Customer banned';

    const SUSPEND_REASON_CUSTOMER_SUSPENDED = 'Customer suspended';

    /** Stored when staff suspends without giving a reason (a translation key, translated on display): a renewal never lifts it. */
    const SUSPEND_REASON_UNSPECIFIED = 'client.alerts.reason_not_specified';

    const STATUS_CANCELLED = 'cancelled';

    const STATUS_PENDING = 'pending';

    const STATUS_EXPIRED = 'expired';

    const STATUS_HIDDEN = 'hidden';

    const ENDED_STATUSES = [self::STATUS_CANCELLED, self::STATUS_EXPIRED, self::STATUS_HIDDEN];

    const FILTERS = [
        'all' => 'all',
        self::STATUS_ACTIVE => 'active',
        self::STATUS_SUSPENDED => 'suspended',
        self::STATUS_CANCELLED => 'cancelled',
        self::STATUS_PENDING => 'pending',
        self::STATUS_EXPIRED => 'expired',
        self::STATUS_HIDDEN => 'hidden',
    ];

    protected string $pricing_key = 'service';

    /**
     * @var string[]
     *
     * @OA\Property(
     *     property="customer_id",
     *     type="integer",
     *     description="The ID of the associated customer",
     *     example=123
     *     ),
     * @OA\Property(
     *     property="uuid",
     *     type="string",
     *     description="The UUID of the service",
     *     example="550e8400-e29b-41d4-a716-446655440000"
     *  ),
     * @OA\Property(
     *     property="name",
     *     type="string",
     *     description="The name of the service",
     *     example="Service name"
     *    ),
     * @OA\Property(
     *     property="type",
     *     type="string",
     *     description="The type of the service",
     *     example="proxmox"
     *   ),
     * @OA\Property(
     *     property="billing",
     *     type="string",
     *     description="The billing of the service",
     *     example="monthly"
     *  ),
     * @OA\Property(
     *     property="server_id",
     *     type="integer",
     *     description="The ID of the associated server",
     *     example=1
     *     ),
     * @OA\Property(
     *     property="product_id",
     *     type="integer",
     *     description="The ID of the associated product (nullable)",
     *     example=1
     *     ),
     * @OA\Property(
     *     property="invoice_id",
     *     type="integer",
     *     description="The ID of the associated invoice for renewal (nullable)",
     *     example=123
     *     ),
     * @OA\Property(
     *     property="status",
     *     type="string",
     *     description="The status of the service",
     *     example="active"
     *    ),
     *  @OA\Property(
     *     property="expires_at",
     *     type="string",
     *     format="date-time",
     *     description="The expiration date of the service",
     *     example="2021-01-01 00:00:00"
     *   ),
     * @OA\Property(
     *     property="suspended_at",
     *     type="string",
     *     format="date-time",
     *     description="The suspension date of the service",
     *     example="2021-01-01 00:00:00"
     *  ),
     * @OA\Property(
     *     property="cancelled_at",
     *     type="string",
     *     format="date-time",
     *     description="The cancellation date of the service",
     *     example="2021-01-01 00:00:00"
     * ),
     * @OA\Property(
     *     property="cancelled_reason",
     *     type="string",
     *     description="The cancellation reason of the service",
     *     example="Service cancelled"
     * ),
     * @OA\Property(
     *     property="notes",
     *      type="string",
     *     description="The notes of the service",
     *     example="Service notes"
     * ),
     * @OA\Property(
     *     property="delivery_errors",
     *     type="STRING",
     *     description="The delivery errors of the service",
     *     example="Delivery errors"
     * ),
     * @OA\Property(
     *     property="delivery_attempts",
     *     type="integer",
     *     description="The delivery attempts of the service",
     *     example=1
     *     ),
     * @OA\Property(
     *     property="renewals",
     *     type="integer",
     *     description="The renewals of the service",
     *     example=1
     *     ),
     * @OA\Property(
     *     property="trial_ends_at",
     *     type="string",
     *     format="date-time",
     *     description="The trial end date of the service",
     *     example="2021-01-01 00:00:00"
     * ),
     * @OA\Property(
     *     property="max_renewals",
     *     type="integer",
     *     description="The maximum renewals of the service",
     *     example=1
     *     ),
     * @OA\Property(
     *     property="data",
     *     type="json",
     *     description="The data of the service",
     *     example={"key":"value"}
     *     ),
     * @OA\Property(
     *     property="currency",
     *     type="string",
     *     description="The currency of the service",
     *      example="USD"
     * ),
     * @OA\Property(
     *     property="suspend_reason",
     *     type="string",
     *     description="The suspension reason of the service",
     *     example="Service suspended"
     * ),
     */
    protected $fillable = [
        'id',
        'customer_id',
        'uuid',
        'name',
        'type',
        'billing',
        'server_id',
        'product_id',
        'pack_id',
        'invoice_id',
        'status',
        'expires_at',
        'suspended_at',
        'cancelled_at',
        'cancelled_reason',
        'cancellation_reason_id',
        'notes',
        'delivery_errors',
        'delivery_attempts',
        'renewals',
        'trial_ends_at',
        'max_renewals',
        'data',
        'currency',
        'suspend_reason',
        'is_cancelled',
        'description',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'suspended_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'trial_ends_at' => 'datetime',
        'data' => TransferCodeDataCast::class,
        'cancellation_reason_id' => 'integer',
        'holds_stock' => 'boolean',
    ];

    protected $hidden = ['holds_stock'];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'renewals' => 0,
        'delivery_attempts' => 0,
        'max_renewals' => null,
        'billing' => 'monthly',
        'currency' => 'EUR',
    ];

    public ?Carbon $last_expires_at = null;

    public static function boot()
    {
        parent::boot();
        self::observe(\App\Observers\ServiceObserver::class);
    }

    /** Every write path, extensions included, keeps the reason of the server and nothing that opens it. */
    public function setDeliveryErrorsAttribute(?string $message): void
    {
        $this->attributes['delivery_errors'] = $message === null ? null : ServerMessage::clean($message);
    }

    public static function getStatuses()
    {
        return [
            self::STATUS_ACTIVE => __('global.states.active'),
            self::STATUS_SUSPENDED => __('global.states.suspended'),
            self::STATUS_CANCELLED => __('global.states.cancelled'),
            self::STATUS_PENDING => __('global.states.pending'),
            self::STATUS_EXPIRED => __('global.states.expired'),
            self::STATUS_HIDDEN => __('global.states.hidden'),
        ];
    }

    public static function countCustomers(bool $active = false)
    {
        if ($active) {
            return self::where('status', self::STATUS_ACTIVE)->select('customer_id')->get()->unique('customer_id')->count();
        }

        return self::select('customer_id')->get()->unique('customer_id')->count();
    }

    public static function getShouldCreateInvoice()
    {
        return self::where('status', self::STATUS_ACTIVE)
            ->whereNull('invoice_id')
            ->whereNull('trial_ends_at')
            ->whereNull('cancelled_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays(setting('days_before_creation_renewal_invoice')))
            ->withRenewalsLeft()
            ->get();
    }

    public static function getShouldExpire()
    {
        $expireAfterDays = (int) setting('days_before_expiration', 7);

        return self::where('status', self::STATUS_SUSPENDED)
            ->whereDoesntHave('metadata', fn ($query) => $query->where('key', 'disable_expiration'))
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->subDays($expireAfterDays))
            ->whereNotIn('services.id', self::renewalsOnTheirWay())
            ->get();
    }

    /**
     * Services whose renewal is paid but not applied yet, or being debited: they do not end meanwhile. Not longer than a
     * payment in progress is trusted, if its answer never comes.
     */
    private static function renewalsOnTheirWay(): Builder
    {
        $since = now()->subDays(Invoice::PAYMENT_IN_PROGRESS_DAYS);

        return InvoiceItem::query()->select('related_id')
            ->where('type', 'renewal')
            ->whereNotNull('related_id')
            ->whereNull(['delivered_at', 'cancelled_at', 'refunded_at'])
            ->whereHas('invoice', fn ($invoice) => $invoice->where(fn ($query) => $query
                ->where(fn ($paid) => $paid->where('status', Invoice::STATUS_PAID)->where('paid_at', '>=', $since))
                ->orWhere(fn ($debited) => $debited->whereIn('status', [Invoice::STATUS_PENDING, Invoice::STATUS_FAILED])
                    ->whereHas('metadata', fn ($metadata) => $metadata->where('key', Invoice::PAYMENT_IN_PROGRESS)->where('updated_at', '>=', $since)))));
    }

    public static function getSubscriptionCanBeRenew()
    {
        return Service::where('status', 'active')
            ->select('services.*')
            ->leftJoin('subscriptions', 'services.id', '=', 'subscriptions.service_id')
            ->whereNotNull('subscriptions.id')
            ->whereNull('subscriptions.cancelled_at')
            ->whereNull('services.cancelled_at')
            ->whereNotNull('invoice_id')
            ->where('subscriptions.state', 'active')
            ->where('subscriptions.billing_day', now()->day)
            // The period is being paid already, perhaps with an upgrade: never a second debit for it.
            ->whereNotIn('services.id', self::renewalsOnTheirWay())
            ->withRenewalsLeft()
            ->get();
    }

    public static function getShouldSuspend()
    {
        $suspendAfterDays = (int) setting('services_suspend_after_unpaid_days', 0);

        return self::whereIn('status', [self::STATUS_ACTIVE, self::STATUS_CANCELLED])
            ->whereDoesntHave('metadata', fn ($query) => $query->where('key', 'disable_suspension'))
            ->where(function ($query) {
                $query->whereNull('cancelled_at')
                    ->orWhere('cancelled_at', '<=', now());
            })
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->subDays($suspendAfterDays))
            ->get();
    }

    public static function getShouldCancel()
    {
        return self::whereNotNull('cancelled_at')
            ->whereNotNull('cancelled_reason')
            ->where('is_cancelled', false)
            ->where('cancelled_at', '<=', now())
            ->where(fn ($query) => $query->where('status', self::STATUS_CANCELLED)->orWhereNotIn('services.id', self::renewalsOnTheirWay()))
            ->get();
    }

    public static function getShouldHidden()
    {
        $retentionDays = (int) setting('services_expire_and_delete_after_days', 90);

        return self::where('status', self::STATUS_EXPIRED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->subDays($retentionDays))
            ->get();
    }

    public static function getShouldNotifyExpiration(array $days)
    {
        return self::where('status', self::STATUS_ACTIVE)
            ->whereDoesntHave('metadata', fn ($query) => $query->whereIn('key', ['disable_expiration', 'disable_notify_expiration']))
            ->whereNull('cancelled_at')
            ->whereNotNull('expires_at')
            ->where(function ($query) use ($days) {
                foreach ($days as $day) {
                    $query->orWhereDate('expires_at', now()->addDays((int) $day)->toDateString());
                }
            })->get();
    }

    public function scopeWithRenewalsLeft($query)
    {
        return $query->where(function ($query) {
            // A zero recorded by an earlier version was never a maximum for the scheduled tasks.
            $query->whereNull('services.max_renewals')
                ->orWhere('services.max_renewals', 0)
                ->orWhereColumn('services.renewals', '<', 'services.max_renewals');
        });
    }

    public function scopeAccessibleBy($query, Customer $customer, string $permission = 'service.show')
    {
        return $query->where(function ($query) use ($customer, $permission) {
            $query->where('customer_id', $customer->id)
                ->orWhereExists(function ($subQuery) use ($customer, $permission) {
                    $subQuery->selectRaw('1')
                        ->from('customer_account_accesses')
                        ->whereColumn('customer_account_accesses.owner_customer_id', 'services.customer_id')
                        ->where('customer_account_accesses.sub_customer_id', $customer->id)
                        ->whereJsonContains('customer_account_accesses.permissions', $permission)
                        ->tap(fn ($accesses) => \App\Models\Account\CustomerAccountAccess::whereOwnerNotBlocked($accesses))
                        ->where(function ($accessQuery) {
                            $accessQuery->where('customer_account_accesses.all_services', true)
                                ->orWhereExists(function ($serviceQuery) {
                                    $serviceQuery->selectRaw('1')
                                        ->from('customer_account_access_service')
                                        ->whereColumn('customer_account_access_service.customer_account_access_id', 'customer_account_accesses.id')
                                        ->whereColumn('customer_account_access_service.service_id', 'services.id');
                                });
                        });
                });
        });
    }

    public function pricingAvailable(?string $currency = null): array
    {
        if ($this->type !== ProductTypeInterface::DOMAIN) {
            return $this->traitPricingAvailable($currency);
        }
        $extension = $this->domainPricingExtension();
        if ($extension === null) {
            return [];
        }
        $billings = ['annually', 'biennially', 'triennially'];

        return collect(app(DomainPricingService::class)->availableForTld(
            $extension, $currency ?? $this->currency, DomainPricingService::ACTION_RENEW
        ))->filter(fn (ProductPriceDTO $price) => in_array($price->recurring, $billings, true))
            ->sortBy(fn (ProductPriceDTO $price) => array_search($price->recurring, $billings, true))
            ->values()->all();
    }

    public function getPriceByCurrency(string $currency, ?string $recurring = null): ProductPriceDTO
    {
        if ($this->type !== ProductTypeInterface::DOMAIN) {
            return $this->traitGetPriceByCurrency($currency, $recurring);
        }
        $billing = $recurring ?? $this->billing;
        $price = collect($this->pricingAvailable($currency))->first(
            fn (ProductPriceDTO $price) => $price->recurring === $billing
        );
        if ($price === null) {
            throw new WrongPaymentException('Domain renewal price is not configured for this TLD, currency and billing period');
        }

        return $price;
    }

    public function hasBilling(string $billing): bool
    {
        if ($this->type !== ProductTypeInterface::DOMAIN) {
            return $this->traitHasBilling($billing);
        }

        return collect($this->pricingAvailable($this->currency))->contains(
            fn (ProductPriceDTO $price) => $price->recurring === $billing
        );
    }

    public function hasPricesForCurrency(?string $currency = null): bool
    {
        return $this->type === ProductTypeInterface::DOMAIN
            ? $this->pricingAvailable($currency ?? $this->currency) !== []
            : $this->traitHasPricesForCurrency($currency);
    }

    private function domainPricingExtension(): ?string
    {
        $extension = trim((string) (($this->data ?? [])['tld'] ?? ''));
        if ($extension !== '') {
            return DomainPricingService::normalizeExtension($extension);
        }
        // Legacy services may only store the domain. Prefer the longest configured suffix.
        $domain = strtolower(trim((string) (($this->data ?? [])['domain'] ?? $this->name), " .\t\n\r"));

        return DomainTld::where('status', 'active')->pluck('extension')
            ->filter(fn (string $tld) => str_ends_with($domain, $tld))
            ->sortByDesc(fn (string $tld) => strlen($tld))->first();
    }

    public function serviceNature(): ServiceNature
    {
        return $this->product?->serviceNature() ?? ServiceNature::Online;
    }

    public function getBillingPrice(?string $billing = null): ProductPriceDTO
    {
        if ($billing == null) {
            $billing = $this->billing;
        }
        if ($this->type === ProductTypeInterface::DOMAIN) {
            return $this->getPriceByCurrency($this->currency, $billing);
        }
        if ($this->product_id == null) {
            $pricing = $this->getPriceByCurrency($this->currency, $billing);
        } else {
            $pricing = PricingService::for($this->id, 'service')->first();
            if ($pricing) {
                return $this->priced($pricing[$billing] ?? 0, $pricing['setup_'.$billing] ?? 0, $this->currency, $billing);
            }
            $pricing = $this->product->getPriceByCurrency($this->currency, $billing);
        }

        return $pricing;
    }

    /**
     * Price to invoice. getBillingPrice() keeps answering with the price of another currency, for the themes that show it.
     *
     * @throws MissingRenewalPriceException when the service has no price for the period in its currency
     */
    public function renewalPrice(?string $billing = null): ProductPriceDTO
    {
        if (! $this->isPricedFor($billing ?? $this->billing)) {
            throw new MissingRenewalPriceException($this->missingPriceMessage($billing ?? $this->billing));
        }

        return $this->getBillingPrice($billing);
    }

    /**
     * Price of the period to come: the one of the new product while a paid upgrade waits for its delivery.
     *
     * @throws MissingRenewalPriceException
     */
    public function nextPeriodPrice(?string $billing = null): ProductPriceDTO
    {
        $product = $this->upgradeAwaitingDelivery()?->newProduct;
        if ($product === null) {
            return $this->renewalPrice($billing);
        }
        $missing = $this->missingRenewalPrice($billing);
        if ($missing !== null) {
            throw new MissingRenewalPriceException($missing);
        }

        return $product->getPriceByCurrency($this->currency, $billing ?? $this->billing);
    }

    public function upgradeAwaitingDelivery(): ?Upgrade
    {
        return Upgrade::where('service_id', $this->id)->awaitingDelivery()->latest('id')->first();
    }

    /** What the team has to fill in before the service can be invoiced for the period, null when its price is set. */
    public function missingRenewalPrice(?string $billing = null): ?string
    {
        $billing ??= $this->billing;
        $product = $this->upgradeAwaitingDelivery()?->newProduct;
        $priced = $product === null ? $this->isPricedFor($billing) : self::hasAmountFor($this->pricingRowOf($product), $billing);

        return $priced ? null : $this->missingPriceMessage($billing, $product);
    }

    private function isPricedFor(string $billing): bool
    {
        return $this->type === ProductTypeInterface::DOMAIN ? $this->hasBilling($billing) : self::hasAmountFor($this->pricingRow(), $billing);
    }

    /** Zero is a price set on purpose, an empty amount is not. The store used to write -1 for a period that is not sold. */
    private static function hasAmountFor(?array $row, string $billing): bool
    {
        return ($row[$billing] ?? -1) >= 0;
    }

    private function missingPriceMessage(string $billing, ?Product $newProduct = null): string
    {
        $help = match (true) {
            $newProduct !== null => 'no_price_upgrade_help',
            $this->type === ProductTypeInterface::DOMAIN => 'no_price_domain_help',
            default => 'no_price_help',
        };
        $prefix = 'provisioning.admin.services.renewals.';

        return __($prefix.'no_price', ['currency' => $this->currency, 'period' => app(RecurringService::class)->get($billing)['translate']])
            .' '.__($prefix.$help, ['product' => $newProduct?->trans('name')]);
    }

    /** Written once for each due date: the scheduled tasks meet the same service at every run. */
    public function reportMissingRenewalPrice(MissingRenewalPriceException $reason): void
    {
        $dueDate = (string) $this->expires_at?->toDateTimeString();
        if ($this->getMetadata(self::UNPRICED_RENEWAL_KEY) === $dueDate) {
            return;
        }
        ActionLog::log(ActionLog::SERVICE_RENEWAL_UNPRICED, self::class, $this->id, null, null, ['message' => $reason->getMessage(), 'expires_at' => $dueDate]);
        $this->attachMetadata(self::UNPRICED_RENEWAL_KEY, $dueDate);
    }

    /** Price to display: null when the service has no renewal price for its currency and its billing period. */
    public function displayedPrice(?string $billing = null): ?ProductPriceDTO
    {
        try {
            return $this->renewalPrice($billing);
        } catch (WrongPaymentException) {
            return null;
        }
    }

    public function displayedPriceLabel(): string
    {
        $price = $this->displayedPrice();

        return $price === null ? __('client.services.price_unavailable') : formatted_price($price->displayPrice(), $this->currency);
    }

    public function getPricing(): Pricing
    {
        return new Pricing($this->pricingRow() ?? ['related_type' => $this->pricing_key, 'related_id' => $this->id, 'currency' => $this->currency]);
    }

    private function ownPricing(): ?array
    {
        return $this->id === null ? null : PricingService::for($this->id, $this->pricing_key)->first();
    }

    /** Amounts in the currency of the service: its own whatever their label, which is the currency of the store, else those of its product. */
    private function pricingRow(): ?array
    {
        $row = $this->ownPricing() ?? $this->pricingRowOf($this->product);

        return $row === null ? null : ['currency' => $this->currency] + $row;
    }

    private function pricingRowOf(?Product $product): ?array
    {
        $row = $product?->getAllPricingCurrency($product->id, $this->currency);

        return $row ?? ($product?->isPricedIn($this->currency) ? $product->getAllPricing($product->id)->first() : null);
    }

    public function allowedBillingsLabels()
    {
        // The current period stays in the list without a price, for the form to be sent.
        return collect($this->pricingAvailable())->pluck('recurring')->push($this->billing)->filter()->unique()
            ->mapWithKeys(fn (string $billing) => [$billing => app(RecurringService::class)->get($billing)['translate']]);
    }

    private function getAllPricing(int $related_id)
    {
        return collect([$this->pricingRow()])->filter();
    }

    private function getAllPricingCurrency(int $related_id, string $currency)
    {
        return $currency === $this->currency ? $this->pricingRow() : null;
    }

    public function pendingInvoiceItems()
    {
        // Initial invoice items reference their services as a comma-separated list.
        $id = (string) $this->id;

        return InvoiceItem::query()
            ->whereNull('delivered_at')
            ->whereNull('cancelled_at')
            ->whereHas('metadata', function ($query) use ($id) {
                $query->where('key', 'services')
                    ->where(function ($query) use ($id) {
                        $query->where('value', $id)
                            ->orWhere('value', 'like', $id.',%')
                            ->orWhere('value', 'like', '%,'.$id)
                            ->orWhere('value', 'like', '%,'.$id.',%');
                    });
            });
    }

    public function invoice()
    {
        return $this->belongsTo(\App\Models\Billing\Invoice::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function server()
    {
        return $this->belongsTo(Server::class)->withTrashed();
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function subscription()
    {
        return $this->hasOne(\App\Models\Billing\Subscription::class)->withTrashed();
    }

    public function pack()
    {
        return $this->belongsTo(Service::class, 'pack_id');
    }

    public function packServices()
    {
        return $this->hasMany(Service::class, 'pack_id');
    }

    public function getSubscription()
    {
        return $this->subscription()->first() ?? new \App\Models\Billing\Subscription;
    }

    public function canSubscribe()
    {
        if ($this->billing == 'onetime') {
            return false;
        }
        if ($this->expires_at == null) {
            return false;
        }

        return $this->cancelled_at === null || $this->cancelled_at->isFuture();
    }

    public function excerptName(int $length = 24)
    {
        return \Str::limit($this->name, $length);
    }

    public function serviceRenewals()
    {
        return $this->hasMany(ServiceRenewals::class);
    }

    public function configoptions()
    {
        return $this->hasMany(ConfigOptionService::class);
    }

    public function pricing()
    {
        return $this->hasMany(Pricing::class, 'related_id')->where('related_type', $this->pricing_key);
    }

    /**
     * @return Pricing[]
     */
    public function getConfigOptionsPrices(): array
    {
        $configOptions = $this->configoptions->where('expired_at', '>', now());
        $prices = [];
        /** @var ConfigOption $configOption */
        foreach ($configOptions as $configOption) {
            $dto = new ConfigOptionDTO($configOption->option, $configOption->value, $configOption->expired_at);
            if ($dto->needRenewal($this)) {
                $prices[] = $configOption->getPricing();
            }
        }

        return $prices;
    }

    public function productType()
    {
        return app('extension')->getProductTypes()->get($this->type, new NoneProductType);
    }

    public function recurring()
    {
        return app(RecurringService::class)->get($this->billing);
    }

    public function upgrades()
    {
        return $this->hasMany(Upgrade::class);
    }

    public function cancellationReason()
    {
        return $this->belongsTo(CancellationReason::class, 'cancellation_reason_id');
    }

    /**
     * Whether the stored suspension reason is the one set by services:expire.
     * Older rows stored that reason translated in the locale of the install,
     * so the translations of every installed locale are accepted too.
     */
    public function isSuspendedForExpiry(): bool
    {
        $reason = $this->suspend_reason;
        if ($reason === self::SUSPEND_REASON_EXPIRED) {
            return true;
        }
        if ($reason === null || $reason === '') {
            return false;
        }
        foreach (glob(lang_path('*'), GLOB_ONLYDIR) ?: [] as $directory) {
            if ($reason === trans(self::SUSPEND_REASON_EXPIRED, [], basename($directory))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The suspension reason as shown to people: the expiry reason is stored as a
     * translation key and is translated here.
     */
    public function suspendReasonLabel(?string $locale = null): ?string
    {
        return self::translateSuspendReason($this->suspend_reason, $locale);
    }

    public static function translateSuspendReason(?string $reason, ?string $locale = null): ?string
    {
        return in_array($reason, [self::SUSPEND_REASON_EXPIRED, self::SUSPEND_REASON_UNSPECIFIED], true) ? __($reason, [], $locale) : $reason;
    }

    public function canRenew()
    {
        if ($this->pack_id !== null || $this->cancelled_at !== null) {
            return false;
        }
        if ($this->expires_at == null) {
            return false;
        }
        if ($this->billing == 'free' || $this->billing == 'onetime') {
            return false;
        }
        if ($this->getMetadata('free_trial_type', null) == 'simple') {
            return false;
        }

        if (! in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED])) {
            return false;
        }

        if ($this->status == self::STATUS_SUSPENDED && ! $this->isSuspendedForExpiry()) {
            return false;
        }

        if (! is_null($this->max_renewals) && $this->renewals >= $this->max_renewals) {
            return false;
        }

        $renewalGraceDays = (int) setting('services_renewal_grace_days', 7);
        $renewalWindowDays = max(0, $renewalGraceDays);

        if ($this->expires_at->copy()->addDays($renewalWindowDays)->isPast()) {
            return false;
        }

        return true;
    }

    public function isFree()
    {
        $price = $this->displayedPrice();

        return $price !== null && $price->price == 0;
    }

    public function canManage()
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_SUSPENDED, self::STATUS_CANCELLED]);
    }

    public function isActivated()
    {
        return $this->status == self::STATUS_ACTIVE;
    }

    public function isSuspended()
    {
        return $this->status == self::STATUS_SUSPENDED;
    }

    public function isCancelled()
    {
        return $this->status == self::STATUS_CANCELLED;
    }

    public function isPending()
    {
        return $this->status == self::STATUS_PENDING;
    }

    public function isExpired()
    {
        return $this->status == self::STATUS_EXPIRED;
    }

    public function isOneTime()
    {
        return $this->billing == 'onetime';
    }

    public function getInvoiceName(?string $billing = null)
    {
        if ($this->product == null) {
            return $this->name;
        }
        if ($this->billing == 'onetime') {
            return $this->name;
        }
        $current = $this->expires_at->format('d/m/y');
        $expiresAt = app(RecurringService::class)->addFrom($this->expires_at, $billing ?? $this->billing);

        return "{$this->product->trans('name')} ({$current} - {$expiresAt->format('d/m/y')})";
    }

    public function getBillableAmount(string $billing, bool $setup = false): float
    {
        $price = $this->getBillingPrice($billing)->base_price;
        if ($setup) {
            $price += $this->getBillingPrice($billing)->base_setup;
        }
        /** @var ProductPriceDTO $configOptionPrice */
        foreach ($this->getConfigOptionsPrices() as $configOptionPrice) {
            $price += $configOptionPrice->base_price;
            if ($setup) {
                $price += $configOptionPrice->base_setup;
            }
        }

        return $price;
    }

    public function discountArray()
    {
        if (! $this->couponId()) {
            return null;
        }
        /** @var Coupon $coupon */
        $coupon = Coupon::find($this->couponId());
        if ($coupon == null || ! $coupon->isValidForServiceRenewal($this)) {
            return null;
        }

        $price = $this->displayedPrice();

        return $price === null ? null : $coupon->discountArray($price->price_ht, 0, $this->billing);
    }

    public function discountAmount()
    {
        return $this->discountedPrice() ?? 0;
    }

    // Null when no coupon applies or without a price: zero is the price of a coupon that covers everything.
    public function discountedPrice(?string $billing = null): ?float
    {
        $billing ??= $this->billing;
        /** @var Coupon|null $coupon */
        $coupon = $this->couponId() ? Coupon::find($this->couponId()) : null;
        if ($coupon == null || ! $coupon->isValidForServiceRenewal($this, $billing)) {
            return null;
        }

        $price = $this->displayedPrice($billing);

        return $price === null ? null : $coupon->applyAmount($price->price_ht, $billing, BasketRow::PRICE);
    }

    public function relatedName(): string
    {
        return __('global.service').' #'.Str::limit($this->uuid, 5).' - '.$this->excerptName().' - '.$this->status.' - '.($this->expires_at ? $this->expires_at->format('d/m/y') : 'None');
    }

    public function notifyExpiration(): bool
    {
        if (! $this->expires_at) {
            return false;
        }
        $remaining = abs((int) \Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $this->expires_at)->diffInDays());
        if ($remaining <= 0) {
            return false;
        }
        if ($remaining == 7 && $this->billing == 'weekly') {
            return false;
        }
        if ($this->getMetadata('disable_notify_expiration')) {
            return false;
        }
        $this->customer->notify(new NotifyExpirationEmail($this, $remaining));

        return true;
    }

    public function canUpgrade()
    {
        if ($this->product_id == null) {
            return false;
        }

        return $this->upgradeProducts()->isNotEmpty();
    }

    /** The products this service can move to: sold in its currency, never at the amount of another one. */
    public function upgradeProducts(): Collection
    {
        if ($this->displayedPrice() === null) {
            return collect();
        }

        return collect($this->product?->getUpgradeProducts())->filter(fn (Product $product) => $product->hasPricesForCurrency($this->currency) && (new UpgradeDTO($this))->isChargeable($product))->values();
    }

    /**
     * The cycles a customer may switch to, priced in the currency of the service. While a paid upgrade waits for its
     * delivery, the new product must be sold for it too.
     *
     * @return ProductPriceDTO[]
     */
    public function billingCyclesAvailable(): array
    {
        $upgrade = $this->upgradeAwaitingDelivery();

        return collect($this->pricingAvailable($this->currency))
            ->filter(fn (ProductPriceDTO $price) => $price->currency === $this->currency)
            // The current cycle stays: it is how the service is billed today, with a price missing or not.
            ->filter(fn (ProductPriceDTO $price) => $price->recurring === $this->billing || $upgrade?->newProduct === null || $upgrade->newProduct->hasPriceFor($this->currency, $price->recurring))
            ->values()->all();
    }

    public function getOptionValue(string $key, $default = null)
    {
        $configOption = $this->configoptions->where('key', $key)->first();
        if ($configOption == null) {
            return $default;
        }

        return $configOption->value;
    }

    public function saveOptions(array $options)
    {
        $configoptions = $this->getConfigOptionsAvailable();
        $keys = $configoptions->map(function ($configoption) {
            return $configoption->key;
        })->toArray();
        $saved = [];
        $configoptionsdto = [];
        $description = $this->description;
        foreach ($options as $key => $value) {
            if ($value == null || ! in_array($key, $keys) || $value == '' || $value == '0') {
                unset($saved[$key]);
            } else {
                $saved[$key] = $value;
                $configoptionsdto[] = new ConfigOptionDTO($configoptions->where('key', $key)->first(), $value, $this->expires_at);
            }
        }
        /** @var ConfigOptionDTO $_item */
        foreach ($configoptionsdto as $_item) {
            $created = $this->configoptions()->create([
                'config_option_id' => $_item->option->id,
                'key' => $_item->option->key,
                'value' => $_item->value,
                'quantity' => $_item->quantity(),
                'expires_at' => $_item->getExpiresAt($this->currency, $this->billing),
            ]);
            $created->keepPriceOf($_item->option, $this->currency);
            $description .= $_item->getBillingDescription().' | ';
        }
        $this->description = $description;
        $this->save();
    }

    public function getConfigOptionsAvailable()
    {
        if ($this->product_id == null) {
            return collect([]);
        }

        return $this->product->configOptions()->get();
    }

    public static function getNotificationContextVariables(): array
    {
        return [
            '%service_name%',
            '%service_status%',
            '%service_expires_at%',
            '%service_price%',
            '%service_billing%',
            '%service_type%',
            '%service_server%',
            '%service_product%',
        ];
    }

    public function toMailData(?string $locale = null): array
    {
        return [
            'name' => $this->name,
            'status' => $this->status,
            'type' => $this->type,
            'billing' => $this->billing,
            'price' => formatted_price((float) $this->price, $this->currency),
            'expires_at' => $this->expires_at?->format('d/m/Y'),
            'server_name' => $this->server?->name,
            'product_name' => $this->product?->name,
        ];
    }

    public function getNotificationVariables(): array
    {
        return [
            '%service_name%' => $this->name,
            '%service_status%' => $this->status,
            '%service_expires_at%' => $this->expires_at ? $this->expires_at->format('d/m/Y') : 'None',
            '%service_price%' => $this->price,
            '%service_billing%' => $this->billing,
            '%service_type%' => $this->type,
            '%service_server%' => $this->server ? $this->server->name : 'None',
            '%service_product%' => $this->product ? $this->product->name : 'None',
        ];
    }

    public function resolveRouteBinding($value, $field = null)
    {
        $model = $this->where('uuid', $value)->first();
        if (! $model && ctype_digit((string) $value)) {
            $model = $this->where('id', $value)->first();
        }

        return $model ?? abort(404);
    }

    public function getRouteKeyName()
    {
        return 'uuid';
    }

    private function couponId()
    {
        if ($this->hasMetadata('coupon_id')) {
            return $this->getMetadata('coupon_id');
        }
        if ($this->hasMetadata('discount')) {
            $discount = json_decode($this->getMetadata('discount'));
            if (property_exists($discount, 'id')) {
                return $discount->id;
            }
        }

        return null;
    }
}
