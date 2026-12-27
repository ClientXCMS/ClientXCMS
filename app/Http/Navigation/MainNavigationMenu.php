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

namespace App\Http\Navigation;

class MainNavigationMenu
{
    public static function getItems(): array
    {
        return [
            [
                'name' => __('global.store'),
                'route' => 'front.store.index',
            ],

            [
                'name' => __('global.basket'),
                'route' => 'front.store.basket',
            ],
        ];
    }
}
