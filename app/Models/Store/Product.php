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

namespace App\Models\Store;

use App\Contracts\Store\ProductTypeInterface;
use App\Core\NoneProductType;
use App\DTO\Store\ProductPriceDTO;
use App\Models\Admin\Permission;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsProduct;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\Traits\PricingInteractTrait;
use App\Models\Provisioning\Service;
use App\Models\Traits\HasMetadata;
use App\Models\Traits\Loggable;
use App\Models\Traits\ModelStatutTrait;
use App\Models\Traits\Translatable;
use App\Rules\SafeUrl;
use App\Services\Domain\DomainPricingService;
use App\Services\Store\ServiceNature;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * @OA\Schema (
 *      schema="ShopProduct",
 *     title="Shop product",
 *     description="Shop product model"
 * )
 *
 * @property int $id
 * @property string $name
 * @property int $group_id
 * @property string $status
 * @property string $description
 * @property bool $pinned
 * @property int $stock
 * @property string $type
 * @property int $sort_order
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property string|null $image
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ConfigOption> $configoptions
 * @property-read int|null $configoptions_count
 * @property-read \App\Models\Store\Group $group
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Metadata> $metadata
 * @property-read int|null $metadata_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Store\Pricing> $pricing
 * @property-read int|null $pricing_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Personalization\Translation> $translations
 * @property-read int|null $translations_count
 *
 * @method static \Database\Factories\Store\ProductFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereGroupId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereImage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product wherePinned($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereSortOrder($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereStock($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Product withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Product extends Model
{
    protected string $pricing_key = 'product';

    private ?ProductPriceDTO $shownPrice = null;

    use HasFactory;
    use HasMetadata;
    use Loggable;
    use ModelStatutTrait;
    use PricingInteractTrait {
        getPriceByCurrency as traitGetPriceByCurrency;
        hasPricesForCurrency as traitHasPricesForCurrency;
        pricingAvailable as traitPricingAvailable;
    }
    use SoftDeletes;
    use Translatable;

    const UNLIMITED_STOCK = -1;

    /**
     * @var string[]
     *
     * @OA\Property(
     *     property="id",
     *     type="integer",
     *     description="The id of the item",
     *     example="10"
     * ),
     *  * @OA\Property(
     *     property="name",
     *     type="string",
     *     description="The name of the item",
     *     example="Sample Item"
     * )
     * @OA\Property(
     *     property="status",
     *     type="string",
     *     description="The status of the item (e.g., Active, Hidden, Unreferenced)",
     *     example="active"
     * )
     * @OA\Property(
     *     property="description",
     *     type="string",
     *     description="A description or details about the item",
     *     example="This is a sample item description."
     * )
     * @OA\Property(
     *     property="sort_order",
     *     type="integer",
     *     description="The order in which the item should be sorted",
     *     example=1
     * )
     * @OA\Property(
     *     property="group_id",
     *     type="integer",
     *     description="The ID of the group to which the item belongs",
     *     example=123
     * )
     * @OA\Property(
     *     property="stock",
     *     type="integer",
     *     description="The stock quantity of the item",
     *     example=50
     * )
     * @OA\Property(
     *     property="type",
     *     type="string",
     *     description="The type of the product",
     *     example="pterodactyl"
     * )
     * @OA\Property(
     *     property="pinned",
     *     type="boolean",
     *     description="Whether the item is pinned or not",
     *     example=true
     * )
     * @OA\Property(
     *     property="image",
     *     type="string",
     *     description="The image URL of the item",
     *     example="storage/products/sample.jpg"
     * )
     */
    protected $fillable = [
        'name',
        'status',
        'description',
        'sort_order',
        'group_id',
        'stock',
        'type',
        'pinned',
        'image',
    ];

    protected $casts = [
        'pinned' => 'boolean',
    ];

    protected $attributes = [
        'status' => 'active',
        'stock' => 10,
        'sort_order' => 0,
    ];

    private array $translatableKeys = [
        'name' => 'text',
        'description' => 'editor',
    ];

    protected $with = ['metadata'];

    public static function translationPermission(): string
    {
        return Permission::MANAGE_PRODUCTS;
    }

    public static function boot()
    {
        parent::boot();
        static::deleting(function ($product) {
            $product->pricing()->delete();
            if ($product->image != null) {
                \Storage::delete($product->image);
            }
            InvoiceItem::where('related_id', $product->id)
                ->where('type', 'product')
                ->whereNull('delivered_at')
                ->update(['cancelled_at' => now()]);
        });
        // The services sold are still renewed at the rate of their product, whose metadata went with it.
        static::deleted(function (Product $product) {
            if (! $product->isForceDeleting() && $product->serviceNature() === ServiceNature::Human) {
                $product->setServiceNature(ServiceNature::Human);
            }
        });
    }

    public function serviceNature(): ServiceNature
    {
        return $this->type === ProductTypeInterface::DOMAIN ? ServiceNature::Online : ServiceNature::of($this->getCachedMetadata());
    }

    public function setServiceNature(ServiceNature $nature): void
    {
        if ($nature === ServiceNature::Online) {
            $this->detachMetadata(ServiceNature::KEY);
        } else {
            $this->attachMetadata(ServiceNature::KEY, $nature->value);
        }
        $this->unsetRelation('metadata');
    }

    public static function getAllProducts(bool $inAdmin = false)
    {
        return self::getAvailable($inAdmin)->pluck('name', 'id')->mapWithKeys(function ($name, $id) {
            return [$id => $name];
        });
    }

    /** @return bool whether a unit was added: only offers with automatic stock, never an unlimited one */
    public static function addStock(?int $id = null)
    {
        if ($id == null || self::find($id)?->getMetadata('auto_stock') == null) {
            return false;
        }

        return self::whereKey($id)->where('stock', '>=', 0)->increment('stock') === 1;
    }

    public function isOutOfStock(): bool
    {
        if ($this->stock == self::UNLIMITED_STOCK) {
            return false;
        }

        return $this->stock == 0;
    }

    /** @return bool whether a unit was taken: zero stays zero, one less would mean unlimited */
    public static function removeStock(?int $id = null)
    {
        if ($id == null) {
            return false;
        }

        return self::whereKey($id)->where('stock', '>', 0)->decrement('stock') === 1;
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function configoptions()
    {
        return $this->hasManyThrough(
            ConfigOption::class,
            ConfigOptionsProduct::class,
            'product_id',
            'id',
            'id',
            'config_option_id'
        )->where('hidden', false)->orderBy('sort_order');
    }

    public function optionsSoldIn(string $currency): Collection
    {
        return $this->configoptions()->get()->map(fn (ConfigOption $option) => $option->soldIn($currency))->filter()->values();
    }

    public function pricing()
    {
        return $this->hasMany(Pricing::class, 'related_id')->where('related_type', 'product');
    }

    public function basket_url()
    {
        if ($this->hasMetadata('basket_url') && SafeUrl::isSafe($this->getMetadata('basket_url'))) {
            return $this->getMetadata('basket_url');
        }
        if ($this->hasMetadata('is_personalized_product')) {
            if ($this->hasMetadata('personalized_product_url') && SafeUrl::isSafe($this->getMetadata('personalized_product_url'))) {
                return $this->getMetadata('personalized_product_url');
            }

            return route('front.support.create');
        }

        return route('front.store.basket.add', $this->id);
    }

    public function data_url()
    {
        return route('front.store.basket.config', $this->id);
    }

    public function basket_title()
    {
        if ($this->hasMetadata('basket_title')) {
            return __($this->getMetadata('basket_title'));
        }
        if ($this->hasMetadata('is_personalized_product')) {
            return trans('store.basket.contactus');
        }

        return trans('store.basket.addtocart');
    }

    public function isPersonalized(): bool
    {
        return $this->hasMetadata('is_personalized_product');
    }

    public function productType(): ProductTypeInterface
    {
        return app('extension')->getProductTypes()->get($this->type, new NoneProductType);
    }

    public function pricingAvailable(?string $currency = null): array
    {
        if ($this->type === ProductTypeInterface::DOMAIN) {
            $tld = request('tld');
            if ($tld !== null && ! is_string($tld)) {
                return [];
            }
            if ($tld === null) {
                $tld = DomainTld::where('status', 'active')
                    ->whereHas('prices', function ($query) use ($currency) {
                        $query->where('action', DomainPricingService::ACTION_REGISTER);
                        if ($currency !== null) {
                            $query->where('currency', $currency);
                        }
                    })->orderBy('extension')->value('extension');
            }

            return $tld ? app(DomainPricingService::class)->availableForTld($tld, $currency) : [];
        }

        return $this->traitPricingAvailable($currency);
    }

    public function hasPricesForCurrency(?string $currency = null): bool
    {
        if ($this->type === ProductTypeInterface::DOMAIN) {
            return DomainTld::where('status', 'active')->whereHas('prices', function ($query) use ($currency) {
                $query->where('action', DomainPricingService::ACTION_REGISTER);
                if ($currency !== null) {
                    $query->where('currency', $currency);
                }
            })->exists();
        }

        return $this->traitHasPricesForCurrency($currency);
    }

    /** Makes the product cards of every theme show this price, whatever currency and cycle they ask for. */
    public function showPrice(ProductPriceDTO $price): void
    {
        $this->shownPrice = $price;
    }

    /** Price of the store, even when showPrice() makes the cards show another one. */
    public function storePrice(string $currency, ?string $recurring = null): ProductPriceDTO
    {
        // The search for a price calls getPriceByCurrency() again on its fallbacks: a copy without the shown price answers them all.
        $product = clone $this;
        $product->shownPrice = null;

        return $product->getPriceByCurrency($currency, $recurring);
    }

    public function getPriceByCurrency(string $currency, ?string $recurring = null): ProductPriceDTO
    {
        if ($this->shownPrice !== null) {
            return $this->shownPrice;
        }
        if ($this->type === ProductTypeInterface::DOMAIN) {
            $tld = request('tld');
            if ($tld !== null && ! is_string($tld)) {
                throw new \UnexpectedValueException('Invalid domain extension.');
            }
            $tld ??= DomainTld::where('status', 'active')
                ->whereHas('prices', fn ($query) => $query->where('action', DomainPricingService::ACTION_REGISTER)->where('currency', $currency))
                ->orderBy('extension')->value('extension');
            // domain products are always billed annually, so we can ignore the $recurring parameter here
            $price = $tld ? app(DomainPricingService::class)->priceFor($tld, $currency, 'annually') : null;

            return $price ?? throw new \UnexpectedValueException('No exact domain price is available for this product.');
        }

        return $this->traitGetPriceByCurrency($currency, $recurring);
    }

    /** @param  int  $quantity  units wanted in all, the ones already in the basket included */
    public function canAddToBasket(int $quantity = 1): bool
    {
        $option = $this->getMetadata('allow_only_as_much_services');
        if ($option != null) {
            if (! str_contains($option, ':')) {
                $option .= ':1';
            }
            [$type, $number] = explode(':', $option);
            if ($type == 'active') {
                $service = Service::where('product_id', $this->id)->where('customer_id', auth('web')->id())->where('status', Service::STATUS_ACTIVE)->count();
                if ($service + $quantity > (int) $number) {
                    return false;
                }
            }
            if ($type == 'all') {
                $service = Service::where('product_id', $this->id)->where('customer_id', auth('web')->id())->count();
                if ($service + $quantity > (int) $number) {
                    return false;
                }
            }
        }
        if ($this->getMetadata('personalized_product_url') != null) {
        }

        return true;
    }

    public function getUpgradeProducts()
    {
        $group = $this->group;
        if ($group == null) {
            return collect();
        }
        if ($group->hasMetadata('disable_upgrade')) {
            return collect();
        }

        return $group->products()->where('status', 'active')->whereNot('id', $this->id)->where('sort_order', '>=', $this->sort_order)->get();
    }

    public function getMetadataLines(): array
    {
        return array_values(array_filter(array_map(
            fn (array $item) => trim($item['text'] ?? ''),
            $this->getProductDescriptionItems()
        )));
    }

    /**
     * Return the short product description as structured, localized items.
     * Legacy `[--]`, `v ` and `x ` metadata remains readable.
     */
    public function getProductDescriptionItems(?string $locale = null): array
    {
        $items = self::parseProductDescription($this->getMetadata('product_description'));
        $translation = json_decode($this->trans('product_description', '', $locale), true);
        $translatedItems = is_array($translation) && ($translation['version'] ?? null) === 2
            ? ($translation['items'] ?? [])
            : [];

        foreach ($items as &$item) {
            if (isset($translatedItems[$item['id']]) && trim((string) $translatedItems[$item['id']]) !== '') {
                $item['text'] = trim((string) $translatedItems[$item['id']]);
            }
        }
        unset($item);

        if ($this->group) {
            $groupItems = self::parseProductDescription($this->group->getMetadata('group_description'));
            $items = array_merge($items, $groupItems);
        }

        return $items;
    }

    public static function parseProductDescription(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);
        if (is_array($decoded) && ($decoded['version'] ?? null) === 2 && is_array($decoded['items'] ?? null)) {
            return array_values(array_filter(array_map(function ($item) {
                if (! is_array($item) || trim((string) ($item['text'] ?? '')) === '') {
                    return null;
                }

                return [
                    'id' => (string) ($item['id'] ?? Str::uuid()),
                    'icon' => self::validProductDescriptionIcon($item['icon'] ?? null),
                    'text' => trim((string) $item['text']),
                ];
            }, $decoded['items'])));
        }

        return array_values(array_filter(array_map(function ($line) {
            $line = trim($line);
            if ($line === '') {
                return null;
            }

            $icon = null;
            if (str_starts_with($line, 'v ')) {
                $icon = 'bi bi-check-lg';
                $line = substr($line, 2);
            } elseif (str_starts_with($line, 'x ')) {
                $icon = 'bi bi-x-lg';
                $line = substr($line, 2);
            }

            return ['id' => (string) Str::uuid(), 'icon' => $icon, 'text' => trim($line)];
        }, explode('[--]', $value))));
    }

    public static function validProductDescriptionIcon(?string $icon): ?string
    {
        $icon = trim((string) $icon);

        return preg_match('/^bi bi-[a-z0-9]+(?:-[a-z0-9]+)*$/', $icon) ? $icon : null;
    }

    public function syncProductDescriptions(array $items, array $translations = []): void
    {
        $normalized = [];
        $usedIds = [];
        foreach ($items as $item) {
            $text = trim((string) ($item['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || isset($usedIds[$id])) {
                $id = (string) Str::uuid();
            }
            $usedIds[$id] = true;
            $normalized[] = [
                'id' => $id,
                'icon' => self::validProductDescriptionIcon($item['icon'] ?? null),
                'text' => $text,
            ];
        }

        $this->translations()->where('key', 'product_description')->delete();
        \Cache::forget('translations_'.self::class.'_'.$this->id);
        if ($normalized === []) {
            $this->detachMetadata('product_description');

            return;
        }

        $this->attachMetadata('product_description', json_encode([
            'version' => 2,
            'items' => $normalized,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $ids = array_column($normalized, 'id');
        foreach ($translations as $locale => $localizedItems) {
            $contents = [];
            foreach ((array) $localizedItems as $id => $text) {
                if (in_array((string) $id, $ids, true) && trim((string) $text) !== '') {
                    $contents[(string) $id] = trim((string) $text);
                }
            }
            if ($contents !== []) {
                $this->saveTranslation('product_description', (string) $locale, json_encode([
                    'version' => 2,
                    'items' => $contents,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
    }

    public function formattedDescriptionLines(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $this->formattedDescription('')) ?: [])));
    }

    public function isNotValid(bool $canUnreferenced = false)
    {
        if ($this->getMetadata('is_personalized_product') == 'true') {
            return true;
        }
        // Si il y n'a pas de stock et que le stock n'est pas désactivé ou rend le produit non valide
        if ($this->stock == 0 && $this->getMetadata('disabled_stock') == null) {
            return true;
        }

        return ! $this->isValid($canUnreferenced);
    }

    public function formattedDescription(string $a = '- '): string
    {
        return \App\Helpers\StringHTML::htmlToPlainLines($this->description ?? '', $a);
    }
}
