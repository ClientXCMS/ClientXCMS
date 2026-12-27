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

namespace App\Models\Store\Basket;

trait BasketCouponTrait
{
    public function subtotalWithoutCoupon()
    {
        return $this->rows->reduce(function ($total, $row) {
            return $total + $row->subtotalWithoutCoupon();
        }, 0);
    }

    public function taxWithoutCoupon()
    {
        return $this->rows->reduce(function ($total, $row) {
            return $total + $row->taxWithoutCoupon();
        }, 0);
    }

    public function totalWithoutCoupon()
    {
        return $this->rows->reduce(function ($total, $row) {
            return $total + $row->totalWithoutCoupon();
        }, 0);
    }

    public function recurringPaymentWithoutCoupon()
    {
        return $this->rows->reduce(function ($total, $row) {
            return $total + $row->recurringPaymentWithoutCoupon();
        }, 0);
    }

    public function setupWithoutCoupon()
    {
        return $this->rows->reduce(function ($total, BasketRow $row) {
            return $total + $row->setupWithoutCoupon();
        }, 0);
    }
}
