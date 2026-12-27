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

namespace App\Models\Billing\Traits;

use App\DTO\Store\ProductPriceDTO;
use App\Models\Store\Pricing;
use App\Services\Store\CurrencyService;
use App\Services\Store\PricingService;
use App\Services\Store\ServiceNature;
use Illuminate\Support\Collection;

trait PricingInteractTrait
{
    public static function onbootPricingInteractTrait()
    {
        static::deleting(function ($model) {
            $model->pricing()->delete();
            PricingService::forgot();
        });
    }

    public function serviceNature(): ServiceNature
    {
        return ServiceNature::Online;
    }

    private function priced(float $price, ?float $setup, string $currency, string $recurring): ProductPriceDTO
    {
        return (new ProductPriceDTO($price, $setup, $currency, $recurring))->forNature($this->serviceNature());
    }

    public function getFirstPrice(): ProductPriceDTO
    {
        /** @var array|null $pricing */
        $pricing = PricingService::for($this->id, $this->pricing_key ?? 'product')->first();
        if ($pricing == null) {
            return $this->priced(0, 0, currency(), 'monthly');
        }
        $pricing = new Pricing($pricing);
        $first = $pricing->getFirstRecurringType();
        if ($first === null) {
            return $this->priced(0, 0, currency(), 'monthly');
        }

        return $this->priced($pricing->$first, $pricing->{"setup_$first"}, $pricing->currency, 'monthly');
    }

    public function pricingAvailable(?string $currency = null): array
    {
        $recurrings = Pricing::getRecurringTypes();
        $available = [];

        if ($currency === null) {
            $pricing = $this->getAllPricing($this->id);
            if ($pricing->isEmpty()) {
                return [];
            }
        } else {
            $pricing = [$this->getAllPricingCurrency($this->id, $currency)];
        }
        if (current($pricing) == null) {
            return $this->pricingAvailable();
        }
        foreach ($pricing as $price) {
            foreach ($recurrings as $recurring) {
                if ($price[$recurring] !== null) {
                    if (! is_float($price[$recurring])) {
                        continue;
                    }
                    $available[] = $this->priced($price[$recurring], $price['setup_'.$recurring], $price['currency'], $recurring);
                }
            }
        }

        return $available;
    }

    public function hasPricesForCurrency(?string $currency = null): bool
    {
        if ($currency == null) {
            $currency = app(CurrencyService::class)->retrieveCurrency();
        }

        // A currency is only sold when the product has its own pricing row in it:
        // getPriceByCurrency() falls back to another currency's amount otherwise.
        return $this->getAllPricingCurrency($this->id, $currency) !== null;
    }

    /** The prices of this currency only: pricingAvailable() lists the other currencies when it has none. */
    public function pricingIn(string $currency): array
    {
        return array_values(array_filter($this->pricingAvailable($currency), fn (ProductPriceDTO $price) => $price->currency === $currency));
    }

    /** An amount only means something in its currency: without a price in it, only what is free everywhere can be sold. */
    public function isPricedIn(string $currency): bool
    {
        $amounts = array_flip(collect(Pricing::getRecurringTypes())->flatMap(fn (string $period) => [$period, 'setup_'.$period])->all());

        return $this->hasPricesForCurrency($currency)
            || $this->getAllPricing($this->id)->every(fn (array $row) => array_filter(array_intersect_key($row, $amounts), fn ($amount) => $amount > 0) === []);
    }

    /**
     * Whether the product is sold for this exact billing cycle in this exact currency,
     * without falling back to another cycle or another currency's pricing row.
     */
    public function hasPriceFor(string $currency, string $billing): bool
    {
        if (! $this->hasPricesForCurrency($currency)) {
            return false;
        }

        return collect($this->pricingAvailable($currency))->contains(fn ($price) => $price->recurring === $billing);
    }

    /**
     * Whether getPriceByCurrency() answers this cycle with the price of another recurring cycle. Good enough to
     * display something, never to charge: a year would cost a month. One-time and free prices fit any cycle.
     */
    public function borrowsPriceFor(string $currency, string $billing): bool
    {
        $pricing = $this->getAllPricingCurrency($this->id, $currency) ?? $this->getAllPricing($this->id)->first();
        if ($pricing === null || isset($pricing[$billing])) {
            return false;
        }
        $borrowed = (new Pricing($pricing))->getFirstRecurringType();

        return $borrowed !== null && $borrowed !== 'onetime' && $pricing[$borrowed] > 0;
    }

    public function hasBilling(string $billing): bool
    {
        $pricing = $this->getAllPricing($this->id);
        foreach ($pricing as $price) {
            if ($price[$billing] !== null) {
                return true;
            }
        }

        return false;
    }

    public function getPriceByCurrency(string $currency, ?string $recurring = null): ProductPriceDTO
    {
        $price = 0;
        $pricing = $this->getAllPricingCurrency($this->id, $currency);
        $setup = 0;
        if ($pricing == null) {
            $pricing = $this->getAllPricing($this->id)->first();
            if ($pricing != null) {
                $pricing = new Pricing($pricing);
                $currency = $pricing->currency;
                if ($recurring == null) {
                    $recurring = $pricing->getFirstRecurringType() ?? 'monthly';
                }
                $price = $pricing->getAttribute($recurring) ?? 0;
                $setup = $pricing->getAttribute('setup_'.$recurring) ?? 0;
                if ($price == 0) {
                    return $this->getPriceByCurrency($currency, $pricing->getFirstRecurringType() ?? 'monthly');
                }
            } else {
                $recurring = 'monthly';
            }
        } else {
            $pricing = new Pricing($pricing);
            if ($recurring == null) {
                $recurring = $pricing->getFirstRecurringType() ?? 'monthly';
            }
            $price = $pricing->getAttribute($recurring) ?? -1;
            $setup = $pricing->getAttribute('setup_'.$recurring) ?? 0;
            if ($price == -1) {
                $default = $pricing->getFirstRecurringType() ?? 'monthly';
                if ($default != $recurring) {
                    return $this->getPriceByCurrency($currency, $default);
                }
            }
        }

        return $this->priced(max(0, $price), $setup, $currency, $recurring);
    }

    public function getAllPricing(int $related_id): Collection
    {
        return PricingService::for($related_id, $this->pricing_key ?? 'product');
    }

    public function getPricing(): Pricing
    {
        $pricing = Pricing::where('related_id', $this->id)->where('related_type', $this->pricing_key ?? 'product')->first();
        if ($pricing == null) {
            return new Pricing(['related_id' => $this->id, 'related_type' => $this->pricing_key ?? 'product', 'currency' => currency()]);
        }

        return $pricing;
    }

    public function getAllPricingCurrency(int $related_id, string $currency)
    {
        return PricingService::forCurrency($related_id, $this->pricing_key ?? 'product', $currency);
    }
}
