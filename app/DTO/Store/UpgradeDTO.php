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

namespace App\DTO\Store;

use App\Events\Core\Service\ServiceUpgradePricing;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Store\RecurringService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;

class UpgradeDTO
{
    private Service $service;

    /** @var array<int, ProductPriceDTO> */
    private array $targetPrices = [];

    const MODE_NO_INVOICE = 'no_invoice';

    const MODE_INVOICE = 'invoice';

    public function __construct(Service $service)
    {
        $this->service = $service;
        if ($this->service->product_id == null) {
            throw new \Exception('Service has no product');
        }
    }

    public static function mustForceRenewal(Service $service)
    {
        if ($service->expires_at == null) {
            return false;
        }
        // si le service est en essai gratuit, on force le renouvellement du service suivant pour ajouter 1 mois
        if ($service->trial_ends_at != null) {
            return true;
        }

        return self::remainingDays($service) <= setting('minimum_days_to_force_renewal_with_upgrade', 3);
    }

    /**
     * Whole days left before the service expires (0 once it has expired).
     * Uses the total length of the interval: the y/m/d components of a
     * DateInterval would drop the full years and months.
     */
    private static function remainingDays(Service $service): int
    {
        return max(0, (int) floor(Carbon::now()->diffInDays($service->expires_at, false)));
    }

    public function generatePrice(Product $product): ProductPriceDTO
    {
        return $this->pricedForCustomer($product, fn () => $this->upgradePrice($product));
    }

    /**
     * Price of the product the service is upgraded to, for the billing cycle the upgrade is charged on.
     * Everything that shows or charges an upgrade reads it, so that both amounts agree.
     */
    public function targetPrice(Product $product): ProductPriceDTO
    {
        return $this->targetPrices[$product->id] ??= $this->pricedForCustomer($product, function () use ($product) {
            $billing = $this->isPaidOnce() ? 'onetime' : $this->service->billing;
            $pricing = new ServiceUpgradePricing($this->service, $product, $billing, $product->storePrice($this->service->currency, $billing));
            event($pricing);

            return $pricing->price();
        });
    }

    /** Paid once, or renewed by this upgrade as it is near its end, the service takes a price for its own period. */
    public function isChargeable(Product $product): bool
    {
        $price = $this->targetPrice($product);

        return $price->currency === $this->service->currency
            && ($price->recurring === $this->service->billing || ($this->service->billing !== 'onetime' && ! self::mustForceRenewal($this->service)));
    }

    private function isPaidOnce(): bool
    {
        return $this->service->billing == 'onetime' || $this->service->expires_at == null;
    }

    private function pricedForCustomer(Product $product, callable $price): ProductPriceDTO
    {
        // A soft-deleted customer still owns the invoice: the upgrade line follows the rate of its header.
        $customer = $this->service->customer ?? $this->service->customer()->withTrashed()->first();

        return TaxesService::withCustomer($customer, $price)->forCustomer($customer)->forNature($product->serviceNature());
    }

    private function upgradePrice(Product $product): ProductPriceDTO
    {
        // Le prix de l'upgrade est nulle car le service va être renouvelé avec le mustForceRenewal
        if ($this->service->trial_ends_at != null) {
            return new ProductPriceDTO(0, 0, $this->service->currency, $this->service->billing, 0);
        }
        $billing = $this->service->billing;
        $price = $this->targetPrice($product);
        if ($this->isPaidOnce()) {
            return $this->withUpgradeSetup($price);
        }
        $datetime = new \DateTime;
        $diff = $datetime->diff($this->service->expires_at);
        $diffInDays = self::remainingDays($this->service);
        // The service counts half a month for a week, which is the length shown and not the one billed.
        $months = fn (string $period) => $period === 'weekly' ? 12 / 52 : max(1, (float) (app(RecurringService::class)->get($period)['months'] ?? 1));
        $periodMonths = $months($billing);
        // Sold for another period only, the product costs its price brought to the length of the one of the service.
        $newPrice = $price->price_ht * ($price->recurring === 'onetime' ? 1 : $periodMonths / $months($price->recurring));
        $periodDifference = $newPrice - $this->service->renewalPrice()->price_ht;
        // A cheaper product gives nothing back: a negative line would make the invoice unpayable.
        if ($billing === 'weekly' && $price->recurring === 'weekly') {
            return $this->withUpgradeSetup($price, max(0.0, round($diffInDays / 7 * $periodDifference, 2)));
        }
        // The price difference is per billing period: spread it over the months of that period.
        $priceDifference = $periodDifference / $periodMonths;
        if ($diff->invert || ($diff->y == 0 && $diff->m == 0)) {
            $prorata = round(($diffInDays / $datetime->format('t')) * $priceDifference, 2);
        } else {
            $prorata = round($diffInDays / 30 * $priceDifference, 2);
        }

        $prorata = max(0.0, $prorata);

        // When the renewal is forced, the next period is charged (and credited to the
        // service) by the renewal line that createInvoiceFromUpgrade adds to the invoice.
        return $this->withUpgradeSetup($price, $prorata);
    }

    private function withUpgradeSetup(ProductPriceDTO $price, ?float $prorataHt = null): ProductPriceDTO
    {
        return new ProductPriceDTO(
            recurringprice: $price->priceHT(),
            setup: setting('add_setupfee_on_upgrade', 'true') == 'true' ? $price->setupHT() : 0.0,
            currency: $price->currency,
            recurring: $price->recurring,
            firstpayment: $prorataHt,
            mode: $price->mode,
            amountsAreHt: true,
        );
    }

    public function createUpgrade(Product $newProduct)
    {
        return Upgrade::create([
            'service_id' => $this->service->id,
            'old_product_id' => $this->service->product_id,
            'new_product_id' => $newProduct->id,
            'customer_id' => $this->service->customer_id,
        ]);
    }

    public function getUpgradeName(Product $newProduct)
    {
        if ($this->isPaidOnce()) {
            return __('client.services.upgrade.upgrade_to2', ['product' => $newProduct->name]);
        }
        $current = Carbon::now();
        $expiresAt = $this->service->expires_at;

        return __('client.services.upgrade.upgrade_to2', ['product' => $newProduct->name])." ({$current->format('d/m/y')} - {$expiresAt->format('d/m/y')})";
    }

    public function getUpgradeDescription(Product $newProduct)
    {
        return '';
    }

    public function toInvoiceItem(Product $newProduct, Upgrade $upgrade)
    {
        $price = $this->generatePrice($newProduct);
        // Without a prorata, the first payment includes the setup fees, which the line carries apart.
        $prorated = $price->firstpayment_ht !== null;

        return [
            'name' => $this->getUpgradeName($newProduct),
            'description' => $this->getUpgradeDescription($newProduct),
            'quantity' => 1,
            'unit_price_ttc' => $prorated ? $price->firstPaymentTTC() : $price->priceTTC(),
            'unit_price_ht' => $prorated ? $price->firstPaymentHT() : $price->priceHT(),
            'unit_setup_ttc' => $price->setupTTC(),
            'unit_setup_ht' => $price->setupHT(),
            'type' => 'upgrade',
            'related_id' => $upgrade->id,
            'data' => ['billing' => $this->service->billing],
        ];
    }
}
