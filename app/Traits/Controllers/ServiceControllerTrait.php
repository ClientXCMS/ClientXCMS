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

namespace App\Traits\Controllers;

use App\Models\Provisioning\Server;
use App\Models\Store\Product;

trait ServiceControllerTrait
{
    private function getProductsList()
    {
        $products = Product::getAllProducts(true);
        $products->put('none', __('global.none'));

        return $products;
    }

    private function getServersList(string $type)
    {
        if ($type == 'none') {
            $servers = Server::getAvailable(true)->get()->pluck('name', 'id');
        } elseif ($type == 'pterobox') {
            $servers = Server::all()->whereIn('type', ['pterobox', 'wisp', 'pterodactyl'])->pluck('name', 'id');

        } else {
            $servers = Server::all()->where('type', $type)->pluck('name', 'id');
        }
        $servers->put('none', __('global.none'));

        return $servers;
    }

    private function getProductTypes()
    {
        return app('extension')->getProductTypes()->keys()->merge(['none'])->mapWithKeys(function ($k) {
            return [$k => $k];
        });
    }
}
