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

namespace App\Contracts\Store;

use App\Models\Store\Product;

interface ProductConfigInterface
{
    public function validate(): array;

    public function render(Product $product);

    public function storeConfig(Product $product, array $parameters);

    public function updateConfig(Product $product, array $parameters);

    public function deleteConfig(Product $product);

    public function getConfig(int $id, $entity = null);

    public function cloneConfig(Product $oldProduct, Product $newProduct);
}
