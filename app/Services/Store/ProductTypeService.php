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

namespace App\Services\Store;

use App\Contracts\Store\ProductTypeInterface;
use Illuminate\Support\Collection;

class ProductTypeService
{
    private Collection $types;

    public function __construct()
    {
        $this->types = collect();
    }

    public function registerType(ProductTypeInterface $type): void
    {
        $this->types->put($type->uuid(), $type);
    }

    public function has(string $key): bool
    {
        return $this->types->has($key);
    }

    public function forProduct(string $type): ?ProductTypeInterface
    {
        return $this->types->get($type);
    }

    public function all(): Collection
    {
        return $this->types;
    }

    public function addProductType(ProductTypeInterface $productType): void
    {
        $this->types = $this->types->merge([$productType->uuid() => $productType]);
    }
}
