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
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Models\Traits\HasMetadata;
use App\Models\Traits\HidesSecretData;
use App\Services\Store\ServiceNature;
use App\Services\Store\TaxesService;
use App\Services\Store\TaxRateResolver;
use App\Support\OrderForm;
use Database\Factories\Core\InvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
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

            return OrderForm::render($this->relatedType(), $this->data ?? [], ['in_admin' => true]);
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
            ->select('invoice_items.*')
            ->where('invoices.status', Invoice::STATUS_PAID)
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->get();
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

            return $this->discount;
        }
        $decoded = json_decode($this->discount);
        if ($decoded == null) {
            if ($force) {
                return $default;
            }

            return null;
        }
        if (property_exists($decoded, 'value_price')) {
            return $decoded;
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

        // Discounts recorded before this version write a thousands separator.
        return (float) str_replace(',', '', $discount->sub_price) + (float) str_replace(',', '', $discount->sub_setup);
    }

    public function couponId()
    {
        $discount = $this->getDiscount();
        if ($discount === null) {
            return null;
        }

        return $discount->id ?? null;
    }

    public function tryDeliver()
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
            return $itemType->tryDeliver($this);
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

    /** True for an unpaid line that nobody owes any more: its service ended, or its period was paid on another invoice since. */
    public function isOutdated(): bool
    {
        if ($this->delivered_at !== null || ! in_array($this->type, ['renewal', 'upgrade'], true)) {
            return false;
        }
        $renewal = $this->type === 'renewal';
        $service = Service::find($renewal ? $this->related_id : Upgrade::whereKey($this->related_id)->value('service_id'));

        return $this->isForEndedService() || $service !== null && ($renewal && $this->isLeftByCancellationOf($service)
            || ServiceRenewals::where('service_id', $service->id)->where('invoice_id', '!=', $this->invoice_id)->where('renewed_at', '>', $this->created_at)->exists());
    }

    /** A service cancelled for the end of its period leaves the invoice that renewed it. A renewal asked for afterwards links it to its own. */
    private function isLeftByCancellationOf(Service $service): bool
    {
        return $service->cancelled_at !== null && $service->invoice_id !== $this->invoice_id && ! $this->invoice->items->contains('type', 'upgrade');
    }

    /** Called in the transaction that extends the service. False when this line was delivered since it was read. */
    public function recordRenewal(): bool
    {
        // On a copy: this one must not look delivered if the transaction fails.
        $line = static::whereKey($this->id)->whereNull('delivered_at')->lockForUpdate()->first();
        if ($line === null) {
            return false;
        }
        $line->delivered_at = now();
        $line->save();
        ServiceRenewals::markRenewed($line);

        return true;
    }

    /** Called first in the transaction that creates the services of this line. The ids stored once no other delivery of the line is creating them. */
    public function holdServices(): ?string
    {
        static::whereKey($this->id)->lockForUpdate()->value('id');
        $this->updateMetadataCache();

        return $this->getMetadata('services');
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
        $this->refunded_at = null;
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
