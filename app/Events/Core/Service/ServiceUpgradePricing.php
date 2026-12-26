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

namespace App\Events\Core\Service;

use App\DTO\Store\ProductPriceDTO;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;

/**
 * Dispatched when the price of the product a service is upgraded to is read, to show it or to invoice it.
 * Listeners may replace the price of the store with setPrice(): the prorata, the setup fees
 * and the renewed period are computed from it. A discount starts from $storePrice, never from the product,
 * which may already show the price that was set. May be dispatched several times for one upgrade.
 */
class ServiceUpgradePricing extends ServiceEvent
{
    private ProductPriceDTO $price;

    public function __construct(
        Service $service,
        public readonly Product $product,
        public readonly string $billing,
        public readonly ProductPriceDTO $storePrice,
    ) {
        parent::__construct($service);
        $this->price = $storePrice;
    }

    public function price(): ProductPriceDTO
    {
        return $this->price;
    }

    public function setPrice(ProductPriceDTO $price): void
    {
        if ($price->currency !== $this->service->currency) {
            throw new \InvalidArgumentException("The upgrade of service #{$this->service->id} is priced in {$this->service->currency}, not in {$price->currency}.");
        }
        if ($price->price_ht < 0 || $price->setup_ht < 0) {
            throw new \InvalidArgumentException("The price of the upgrade of service #{$this->service->id} cannot be negative.");
        }
        $this->price = $price;
    }
}
