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

namespace App\Models\Billing;

use App\Addons\Freetrial\DTO\FreetrialDTO;
use App\Addons\Fund\DTO\AddFundDTO;
use App\Addons\Giftcard\Models\Giftcard;
use App\Casts\JsonToObject;
use App\Contracts\Store\ProductTypeInterface;
use App\DTO\Store\ProductDataDTO;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Models\Traits\HasMetadata;
use App\Models\Traits\HidesSecretData;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use App\Services\Store\TaxRateResolver;
use Database\Factories\Core\InvoiceItemFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * @OA\Schema (
 *     schema="InvoiceItem",
 *     title="Invoice Item",
 *     description="A product or service included in an invoice",
 *     required={"invoice_id", "name", "quantity", "unit_price_ht"},
 *
 *     @OA\Property(property="id", type="integer", example=3001),
 *     @OA\Property(property="invoice_id", type="integer", example=1001),
 *     @OA\Property(property="name", type="string", example="Web Hosting - Premium"),
 *     @OA\Property(property="description", type="string", example="Includes 10GB of storage and SSL certificate"),
 *     @OA\Property(property="quantity", type="integer", example=1),
 *     @OA\Property(property="unit_price_ht", type="number", format="float", example=50.00),
 *     @OA\Property(property="unit_setup_ht", type="number", format="float", example=10.00),
 *     @OA\Property(property="unit_price_ttc", type="number", format="float", example=72.00),
 *     @OA\Property(property="unit_setup_ttc", type="number", format="float", example=12.00),
 *     @OA\Property(property="type", type="string", example="service"),
 *     @OA\Property(property="related_id", type="integer", nullable=true, example=5),
 *     @OA\Property(property="delivered_at", type="string", format="date-time", nullable=true, example="2024-05-10T09:00:00Z"),
 *     @OA\Property(property="cancelled_at", type="string", format="date-time", nullable=true, example=null),
 *     @OA\Property(property="refunded_at", type="string", format="date-time", nullable=true, example=null),
 *     @OA\Property(property="data", type="object", description="Custom data associated with this item"),
 *     @OA\Property(property="discount", type="object", description="Optional discount structure for the item"),
 *     @OA\Property(property="parent_id", type="integer", nullable=true, example=null)
 * )
 *
 * @property int $id
 * @property string $name
 * @property string $description
 * @property int $quantity
 * @property mixed|null $discount
 * @property float $unit_price_ht
 * @property float $unit_setup_ht
 * @property float $unit_price_ttc
 * @property float $unit_setup_ttc
 * @property int $invoice_id
 * @property string $type
 * @property int|null $related_id
 * @property array $data
 * @property \Illuminate\Support\Carbon|null $delivered_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $refunded_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int|null $parent_id
 * @property float $unit_original_price
 * @property float $unit_original_setupfees
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, InvoiceItem> $childrens
 * @property-read int|null $childrens_count
 * @property-read \App\Models\Billing\Invoice $invoice
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Metadata> $metadata
 * @property-read int|null $metadata_count
 * @property-read InvoiceItem|null $parent
 *
 * @method static \Database\Factories\Core\InvoiceItemFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereCancelledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereData($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereDeliveredAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereDiscount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereInvoiceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereParentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereQuantity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereRefundedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereRelatedId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereUnitOriginalPrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereUnitOriginalSetupfees($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereUnitPriceHt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereUnitPriceTtc($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereUnitSetupHt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereUnitSetupTtc($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|InvoiceItem withoutTrashed()
 *
 * @mixin \Eloquent
 */
class InvoiceItem extends Model
{
    use HasFactory;
    use HasMetadata;
    use HidesSecretData;
    use SoftDeletes;

    /** Each has its mention in the einvoicing translations. */
    public const UNTAXED_CATEGORIES = ['reverse_charge', 'out_of_scope'];

    protected $fillable = [
        'invoice_id',
        'description',
        'name',
        'quantity',
        'unit_price',
        'discount',
        'unit_price_ttc',
        'unit_price_ht',
        'unit_setup_ht',
        'unit_setup_ttc',
        'vat_rate',
        'tax_category',
        'tax_exemption_reason',
        'operation_category',
        'type',
        'related_id',
        'delivered_at',
        'cancelled_at',
        'refunded_at',
        'data',
        'parent_id',
    ];

    protected $attributes = [
        'data' => '[]',
        'discount' => '[]',
    ];

    protected $casts = [
        'data' => 'array',
        'discount' => JsonToObject::class,
        'unit_price_ttc' => 'float',
        'unit_price_ht' => 'float',
        'unit_setup_ttc' => 'float',
        'unit_setup_ht' => 'float',
        'vat_rate' => 'decimal:4',
        'quantity' => 'integer',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'refunded_at' => 'datetime',
        'invoice_id' => 'integer',
        'related_id' => 'integer',
        'type' => 'string',
    ];

    /**
     * Item data keys holding a third party credential (domain transfer EPP code): kept
     * encrypted at rest and never serialised (API, exports). See isSecretDataKey() for the
     * passwords and the keys declared by the extensions, which are not serialised either.
     */
    public const SECRET_DATA_KEYS = ['auth_code', 'auth_code_encrypted'];

    // A reservation older than this was left by a stopped run and can be taken again; it outlasts a slow provisioning.
    public const DELIVERY_RESERVATION_MINUTES = 30;

    /**
     * Encrypt the transfer auth code of basket data before it is stored on the item.
     */
    public static function protectData(mixed $data): mixed
    {
        if (! is_array($data) || ! array_key_exists('auth_code', $data)) {
            return $data;
        }
        if (is_string($data['auth_code']) && $data['auth_code'] !== '') {
            $data['auth_code_encrypted'] = Crypt::encryptString($data['auth_code']);
        }
        unset($data['auth_code']);

        return $data;
    }

    /**
     * Item data as the provisioning (service data, registrar transfer) expects it,
     * with the auth code in clear.
     */
    public static function revealData(mixed $data): mixed
    {
        if (! is_array($data) || ! array_key_exists('auth_code_encrypted', $data)) {
            return $data;
        }
        try {
            $data['auth_code'] = Crypt::decryptString($data['auth_code_encrypted']);
            unset($data['auth_code_encrypted']);
        } catch (DecryptException) {
            // Kept, so that saving the data again does not lose a code that a restored key would read.
            $data['auth_code'] = null;
        }

        return $data;
    }

    protected static function boot()
    {
        parent::boot();
        static::observe(\App\Observers\InvoiceItemObserver::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function cancel()
    {
        $this->cancelled_at = now();
        $this->save();
    }

    public function refund()
    {
        $this->refunded_at = now();
        $this->save();
    }

    public function price()
    {
        return $this->unit_price_ht * $this->quantity + $this->unit_setup_ht * $this->quantity;
    }

    public function netAmount(): float
    {
        return round($this->price() - $this->discountTotal(), 2);
    }

    public function canDisplayDescription()
    {
        if (Str::startsWith($this->description, 'Created from') || Str::startsWith($this->description, 'Add extra')) {
            return false;
        }

        return $this->description != $this->name;
    }

    /**
     * @return Product|Service|\App\Models\Billing\CustomItem|AddFundDTO|FreetrialDTO|Giftcard
     *
     * @throws \Exception
     */
    public function relatedType()
    {
        $types = collect(app('extension')->getInvoiceItems());
        $type = $this->type;
        $itemType = $types->first(function ($item) use ($type) {
            if (is_array($item->type())) {
                return in_array($type, $item->type());
            }

            return $item->type() === $type;
        });

        if ($itemType) {
            return $itemType->relatedType($this);
        }

        throw new \Exception('InvoiceItem : Unknown type '.$this->type);
    }

    public function billing()
    {
        return $this->data['billing'] ?? 'monthly';
    }

    public function renderHTML(bool $inAdmin = false)
    {
        if ($this->relatedType() instanceof Product) {
            if ($this->relatedType()->productType()->data($this->relatedType()) == null) {
                return '';
            }

            return $this->relatedType()->productType()->data($this->relatedType())->render(new ProductDataDTO($this->relatedType(), $this->data + ['in_admin' => true], [], []));
        }
    }

    protected static function newFactory()
    {
        return InvoiceItemFactory::new();
    }

    public static function findItemsMustDeliver(): Collection
    {
        return self::where('delivered_at', null)
            ->where('cancelled_at', null)
            ->where('refunded_at', null)
            ->notBeingDelivered()
            ->select('invoice_items.*')
            ->where('invoices.status', Invoice::STATUS_PAID)
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->get();
    }

    public function isDeliverable(): bool
    {
        return $this->delivered_at === null
            && $this->cancelled_at === null
            && $this->refunded_at === null
            && $this->invoice?->status === Invoice::STATUS_PAID;
    }

    /**
     * True when this unpaid line was priced for a service that has changed since: the cheap plan of a service
     * upgraded meanwhile, the days that were left on a service renewed meanwhile, the price difference of another
     * billing cycle, or a service that has ended. What counts is the payment of the other line, not its delivery.
     */
    public function isOutdated(): bool
    {
        if ($this->isForEndedService()) {
            return true;
        }
        if ($this->type === 'renewal') {
            return Upgrade::where('service_id', $this->related_id)
                ->where(fn ($query) => $query->whereNull('invoice_id')->orWhere('invoice_id', '!=', $this->invoice_id))
                ->where('new_product_id', '!=', $this->data['product_id'] ?? 0)
                ->where(fn ($query) => $query->awaitingDelivery()
                    ->orWhere(fn ($query) => $query->where('upgraded', true)->where('updated_at', '>=', $this->created_at ?? now())))
                ->exists();
        }
        if ($this->type === 'upgrade') {
            $upgrade = Upgrade::find($this->related_id);

            return $upgrade !== null && ($upgrade->old_product_id != $upgrade->service?->product_id
                // Lines of earlier versions do not name their cycle.
                || ($this->data['billing'] ?? $upgrade->service->billing) !== $upgrade->service->billing
                // Another upgrade is paid: it only has to be delivered.
                || Upgrade::where('service_id', $upgrade->service_id)->whereKeyNot($upgrade->id)->awaitingDelivery()->exists()
                || self::where('type', 'renewal')
                    ->where('related_id', $upgrade->service_id)
                    ->where('invoice_id', '!=', $this->invoice_id)
                    ->where(fn ($query) => $query->where('delivered_at', '>=', $upgrade->created_at ?? now())
                        ->orWhere(fn ($query) => $query->whereNull(['delivered_at', 'cancelled_at', 'refunded_at'])
                            ->whereHas('invoice', fn ($invoice) => $invoice->where('status', Invoice::STATUS_PAID))))
                    ->exists());
        }

        return false;
    }

    /** True for the renewal or the upgrade of a service that was cancelled, expired or deleted after this line was written. */
    public function isForEndedService(): bool
    {
        if ($this->type === 'renewal') {
            $service = Service::withTrashed()->find($this->related_id);

            return $service === null || $service->wasTerminatedSince($this->created_at ?? now());
        }
        if ($this->type === 'upgrade') {
            $upgrade = Upgrade::find($this->related_id);

            return $upgrade !== null && ($upgrade->service === null || $upgrade->service->isTerminated());
        }

        return false;
    }

    /** A paid line that is not delivered is written once in the history of its invoice, for staff to act on. */
    public function logRefusedDelivery(int $serviceId): void
    {
        $known = InvoiceLog::where('invoice_id', $this->invoice_id)->where('status', InvoiceLog::DELIVERY_REFUSED)->get()
            ->contains(fn (InvoiceLog $log) => ($log->context['line'] ?? null) === $this->id);
        if (! $known) {
            logger()->error('Paid invoice line not delivered: its service has ended', ['invoice_id' => $this->invoice_id, 'line' => $this->id, 'service_id' => $serviceId]);
            InvoiceLog::log($this->invoice, InvoiceLog::DELIVERY_REFUSED, ['line' => $this->id, 'name' => $this->name, 'service_id' => $serviceId]);
        }
    }

    // The customer pays the whole invoice: before the payment, a line is removed from the draft or the invoice is cancelled.
    public function isCancellable(): bool
    {
        return $this->cancelled_at === null && $this->invoice?->status === Invoice::STATUS_PAID;
    }

    public function scopeNotBeingDelivered(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('invoice_items.delivering_at')
            ->orWhere('invoice_items.delivering_at', '<', now()->subMinutes(self::DELIVERY_RESERVATION_MINUTES)));
    }

    /**
     * Runs $deliver only for the caller whose atomic write reserves this undelivered line, so a paid line is delivered once.
     */
    public function whileReservedForDelivery(callable $deliver, mixed $whenBusy = false): mixed
    {
        $reserved = static::whereKey($this->id)->whereNull(['delivered_at', 'cancelled_at', 'refunded_at'])->notBeingDelivered()->toBase()->update(['delivering_at' => now()]) === 1;
        if (! $reserved) {
            return $whenBusy;
        }
        try {
            return $deliver();
        } finally {
            static::whereKey($this->id)->toBase()->update(['delivering_at' => null]);
        }
    }

    public function hasDiscount()
    {
        if ($this->discount == null) {
            return false;
        }

        return ! empty($this->discount);
    }

    public function getDiscount(bool $force = true)
    {
        $default = new \stdClass;
        $default->value_price = 0;
        $default->value_setup = 0;
        $default->sub_price = 0;
        $default->sub_setup = 0;
        $default->type = 'fixed';
        $default->code = '';
        if (! $this->hasDiscount()) {
            if ($force) {
                return $default;
            }

            return null;
        }
        if (is_object($this->discount)) {
            if (! property_exists($this->discount, 'value_price')) {
                if ($force) {
                    return $default;
                }

                return null;
            }

            return $this->readableDiscount($this->discount);
        }
        $decoded = json_decode($this->discount);
        if ($decoded == null) {
            if ($force) {
                return $default;
            }

            return null;
        }
        if (property_exists($decoded, 'value_price')) {
            return $this->readableDiscount($decoded);
        }
        if ($force) {
            return $default;
        }

        return null;
    }

    public function getDiscountLabel()
    {
        $discount = $this->getDiscount();
        if ($discount === null) {
            return null;
        }
        $code = $discount->code;
        if (! property_exists($discount, 'value_price') || $discount->value_price == 0) {
            return null;
        }
        if ($discount->type == 'fixed') {
            return __('coupon.coupon_label', ['code' => $code, 'discount' => '-'.formatted_price($discount->value_price, $this->invoice->currency)]);
        }

        return __('coupon.coupon_label', ['code' => $code, 'discount' => '-'.$discount->value_price.'%']);
    }

    public function discountTotal()
    {
        $discount = $this->getDiscount();
        if ($discount === null) {
            return 0;
        }

        // Older lines may hold "1,000.00".
        $amount = fn ($value) => (float) str_replace(',', '', (string) $value);

        return $amount($discount->sub_price) + $amount($discount->sub_setup);
    }

    // Discounts recorded before 2.18 write a thousands separator. The copy leaves the recorded line as it is.
    private function readableDiscount(\stdClass $discount): \stdClass
    {
        $readable = clone $discount;
        foreach (['sub_price', 'sub_setup'] as $amount) {
            $readable->$amount = (float) str_replace(',', '', (string) ($discount->$amount ?? 0));
        }

        return $readable;
    }

    public function couponId()
    {
        $discount = $this->getDiscount();
        if ($discount === null) {
            return null;
        }

        return $discount->id ?? null;
    }

    /**
     * @param  mixed  $whenBusy  returned instead of delivering when another delivery holds this line
     */
    public function tryDeliver(mixed $whenBusy = false)
    {
        $types = collect(app('extension')->getInvoiceItems());
        $type = $this->type;
        $itemType = $types->first(function ($item) use ($type) {
            if (is_array($item->type())) {
                return in_array($type, $item->type());
            }

            return $item->type() === $type;
        });

        if ($itemType) {
            return $this->whileReservedForDelivery(fn () => $itemType->tryDeliver($this), $whenBusy);
        }

        return false;
    }

    /** Renews the service of this line. The renewal of a cancelled service does not restore it: the staff is told to give the payment back or to restore the service. */
    public function renewService(Service $service): void
    {
        $service->renew($this->data['billing'] ?? null);
        if ($service->cancelled_at !== null) {
            InvoiceLog::log($this->invoice, InvoiceLog::CANCELLED_SERVICE_RENEWED, ['service_id' => $service->id, 'service' => $service->name]);
            logger()->warning('A renewal was paid for a cancelled service', ['invoice_id' => $this->invoice_id, 'service_id' => $service->id]);
        }
    }

    public function childrens()
    {
        return $this->hasMany(InvoiceItem::class, 'parent_id');
    }

    public function parent()
    {
        return $this->belongsTo(InvoiceItem::class, 'parent_id');
    }

    public function uncancel()
    {
        $this->cancelled_at = null;
        $this->save();
    }

    public function configoptions()
    {
        return $this->childrens()->where('type', 'config_option')->get();
    }

    // Kept on the line: changing the product later leaves the invoices already written as they are.
    public function serviceNature(): ServiceNature
    {
        return ServiceNature::of($this->data);
    }

    /** What the line sells, when nobody chose its nature. */
    public function natureOfOrigin(): ServiceNature
    {
        $source = match (true) {
            $this->parent_id !== null => $this->parent,
            in_array($this->type, ProductTypeInterface::ALL, true) => Product::withTrashed()->find($this->related_id),
            $this->type === 'renewal' => Service::withTrashed()->find($this->related_id),
            $this->type === 'upgrade' => Upgrade::find($this->related_id)?->newProduct,
            default => null,
        };

        return $source?->serviceNature() ?? ServiceNature::Online;
    }

    /** The amount the store enters its prices in stays, the other one follows the rate of the new nature. */
    public function changeNature(ServiceNature $nature): static
    {
        $customer = $this->invoice?->customer;
        $before = TaxesService::getVatPercent(null, $customer, $this->serviceNature());
        $this->data = $nature->writeOn($this->data);
        $rate = TaxesService::getVatPercent(null, $customer, $nature);
        if ((float) $before === (float) $rate) {
            return $this;
        }
        foreach (['unit_price', 'unit_setup'] as $amount) {
            if (setting('store_mode_tax', TaxesService::MODE_TAX_EXCLUDED) === TaxesService::MODE_TAX_INCLUDED) {
                $this->{$amount.'_ht'} = $this->{$amount.'_ttc'} / (1 + $rate / 100);
            } else {
                $this->{$amount.'_ttc'} = $this->{$amount.'_ht'} * (1 + $rate / 100);
            }
        }
        $this->vat_rate = $rate;

        return $this;
    }

    // A line older than the stored rates says its own; one without any price with tax follows the customer.
    public function appliedVatRate(): float
    {
        return (float) ($this->vat_rate ?? ((float) $this->unit_price_ttc > 0 ? $this->vatRateOfAmounts() : TaxesService::getVatPercent(null, $this->invoice?->customer, $this->serviceNature())));
    }

    // An extension writes amounts without a rate: a line written without tax, or at the rate of an older quote, keeps the rate its amounts say.
    public function vatRateOfAmounts(): float
    {
        $ht = (float) $this->unit_price_ht + (float) $this->unit_setup_ht;
        $ttc = (float) $this->unit_price_ttc + (float) $this->unit_setup_ttc;
        foreach ([$this->vat_rate, app(TaxRateResolver::class)->percentFor($this->invoice?->customer, null, $this->serviceNature())] as $rate) {
            // Two amounts of a line, each rounded to the cent.
            if ($rate !== null && abs($ttc - $ht * (1 + (float) $rate / 100)) < 0.011) {
                return (float) $rate;
            }
        }

        return $ht > 0 ? round(($ttc - $ht) / $ht * 100, 4) : 0;
    }
}
