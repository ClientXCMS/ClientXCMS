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

use App\Core\Gateway\BalanceType;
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
     * Available gateways for a payment in $currency: the balance is left out of any other currency than its own.
     */
    public static function getAvailableFor(?string $currency): Collection
    {
        return collect(self::getAvailable())->reject(fn (Gateway $gateway) => $gateway->uuid === BalanceType::UUID && ! BalanceType::acceptsCurrency($currency))->values();
    }

    public static function forgotAvailable()
    {
        Cache::forget('gateways');
    }
}
