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

namespace App\Listeners\Store\Basket;

use App\Models\Store\Basket\Basket;
use Illuminate\Auth\Events\Login;

class BasketMerge
{
    /**
     * Handle the event.
     */
    public function handle(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }
        Basket::getBasket()->mergeBasket($event->user);
    }
}
