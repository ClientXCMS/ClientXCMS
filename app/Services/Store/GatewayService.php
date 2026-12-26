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

namespace App\Services\Store;

use App\Contracts\Store\GatewayTypeInterface;
use App\Models\Billing\Gateway;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class GatewayService
{
    /**
     * Get available gateways
     * 0 to get only balance gateways
     * Any other number to get all gateways with amount
     *
     * @return array|void
     */
    public static function getAvailable()
    {
        if (! is_installed()) {
            return [];
        }

        return Cache::remember('gateways', 60 * 60 * 24, function () {
            return Gateway::getAvailable()->get();
        });
    }

    /**
     * Available gateways for a payment in $currency, without those whose type refuses it.
     */
    public static function getAvailableFor(?string $currency): Collection
    {
        return collect(self::getAvailable())->filter(fn (Gateway $gateway) => self::accepts($gateway->paymentType(), $currency))->values();
    }

    public static function findAvailableFor(?string $uuid, ?string $currency): ?Gateway
    {
        $gateway = Gateway::getAvailable()->where('uuid', $uuid)->first();

        return $gateway !== null && self::accepts($gateway->paymentType(), $currency) ? $gateway : null;
    }

    /**
     * Optional contract: a type that only takes some currencies defines acceptsCurrency(string $currency): bool.
     */
    public static function accepts(GatewayTypeInterface $type, ?string $currency): bool
    {
        return ! method_exists($type, 'acceptsCurrency') || $type->acceptsCurrency((string) $currency);
    }

    public static function forgotAvailable()
    {
        Cache::forget('gateways');
    }
}
