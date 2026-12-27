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

namespace App\Abstracts;

use App\Contracts\Store\ProductDataInterface;
use App\DTO\Store\ProductDataDTO;
use App\Http\Middleware\WithoutCredentials;

abstract class AbstractProductData implements ProductDataInterface
{
    protected array $parameters = [];

    public function primary(ProductDataDTO $productDataDTO): string
    {
        return $this->parameters[0] ?? '';
    }

    public function validate(): array
    {
        return [];
    }

    public function parameters(ProductDataDTO $productDataDTO): array
    {
        return collect($productDataDTO->parameters)->filter(function ($value, $key) {
            return in_array($key, $this->parameters);
        })->toArray();
    }

    /**
     * Fields of the service data that the client API may return to the customer.
     *
     * @return array<int, string>
     */
    public function clientFields(): array
    {
        return array_values(array_filter($this->parameters, fn ($field) => ! WithoutCredentials::namesCredential($field)));
    }

    public function render(ProductDataDTO $productDataDTO)
    {
        return 'Please override render method in your product data class';
    }

    public function renderAdmin(ProductDataDTO $productDataDTO)
    {
        return $this->render($productDataDTO);
    }
}
