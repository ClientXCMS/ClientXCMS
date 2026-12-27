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

use App\DTO\Store\ProductDataDTO;

interface ProductDataInterface
{
    public function primary(ProductDataDTO $productDataDTO): string;

    public function validate(): array;

    public function parameters(ProductDataDTO $productDataDTO): array;

    public function render(ProductDataDTO $productDataDTO);

    public function renderAdmin(ProductDataDTO $productDataDTO);
}
