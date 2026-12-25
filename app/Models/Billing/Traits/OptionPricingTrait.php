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
use App\Services\Store\RecurringService;

/**
 * An option follows the billing period of its product: a period without a price of its own costs the price of the
 * closest one, brought to its length.
 */
trait OptionPricingTrait
{
    use PricingInteractTrait;

    public function getPriceByCurrency(string $currency, ?string $recurring = null): ProductPriceDTO
    {
        $pricing = new Pricing($this->getAllPricingCurrency($this->id, $currency) ?? $this->getAllPricing($this->id)->first() ?? []);
        $currency = $pricing->currency ?? $currency;
        $recurring ??= $pricing->getFirstRecurringType() ?? 'monthly';
        $source = $this->closestPricedPeriod($pricing, $recurring);
        if ($source === null) {
            return new ProductPriceDTO(0, $pricing->getAttribute('setup_'.$recurring), $currency, $recurring);
        }
        $price = (float) $pricing->getAttribute($source);
        $setup = $pricing->getAttribute('setup_'.$source);
        if ($source === $recurring || $source === 'onetime' || $recurring === 'onetime') {
            return new ProductPriceDTO($price, $setup, $currency, $source);
        }

        return new ProductPriceDTO(store_round($price * $this->monthsOf($recurring) / $this->monthsOf($source), 2), $setup, $currency, $recurring);
    }

    /** An amount only means something in its currency: without a price in it, only what is free everywhere can be sold. */
    public function isPricedIn(string $currency): bool
    {
        $amounts = array_flip(collect(Pricing::getRecurringTypes())->flatMap(fn (string $period) => [$period, 'setup_'.$period])->all());

        return $this->hasPricesForCurrency($currency)
            || $this->getAllPricing($this->id)->every(fn (array $row) => array_filter(array_intersect_key($row, $amounts), fn ($amount) => $amount > 0) === []);
    }

    private function closestPricedPeriod(Pricing $pricing, string $recurring): ?string
    {
        $priced = collect(Pricing::getRecurringTypes())->filter(fn (string $period) => $pricing->getAttribute($period) !== null && $pricing->getAttribute($period) >= 0);
        if ($priced->contains($recurring)) {
            return $recurring;
        }
        $periods = $priced->reject(fn (string $period) => $period === 'onetime')->sortBy(fn (string $period) => $this->monthsOf($period));

        return $periods->last(fn (string $period) => $this->monthsOf($period) <= $this->monthsOf($recurring)) ?? $periods->first() ?? $priced->first();
    }

    // The service counts half a month for a week, which is the length shown and not the one billed.
    private function monthsOf(string $recurring): float
    {
        return $recurring === 'weekly' ? 12 / 52 : (float) app(RecurringService::class)->get($recurring)['months'];
    }
}
