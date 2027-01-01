<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Services\Core;

use App\Core\Gateway\BalanceType;
use App\Core\Gateway\BankTransfertType;
use App\Core\Gateway\MollieType;
use App\Core\Gateway\NoneGatewayType;
use App\Core\Gateway\PayPalExpressCheckoutType;
use App\Core\Gateway\PayPalMethodType;
use App\Core\Gateway\SquareType;
use App\Core\Gateway\StancerType;
use App\Core\Gateway\StripeType;
use App\Core\Gateway\SumUpType;
use Illuminate\Support\Collection;

class PaymentTypeService
{
    private Collection $paymentMethods;

    public function __construct()
    {
        $this->paymentMethods = collect([
            PayPalMethodType::UUID => PayPalMethodType::class,
            PayPalExpressCheckoutType::UUID => PayPalExpressCheckoutType::class,
            StripeType::UUID => StripeType::class,
            BalanceType::UUID => BalanceType::class,
            BankTransfertType::UUID => BankTransfertType::class,
            NoneGatewayType::UUID => NoneGatewayType::class,
            StancerType::UUID => StancerType::class,
            MollieType::UUID => MollieType::class,
            SumUpType::UUID => SumUpType::class,
            SquareType::UUID => SquareType::class,
        ]);
    }

    public function all()
    {
        return $this->paymentMethods;
    }

    public function get(string $uuid)
    {
        return app($this->paymentMethods->get($uuid));
    }

    public function add(string $uuid, string $class)
    {
        $this->paymentMethods = $this->paymentMethods->merge([$uuid => $class]);
    }

    public function has(string $uuid): bool
    {
        return $this->paymentMethods->has($uuid);
    }
}
