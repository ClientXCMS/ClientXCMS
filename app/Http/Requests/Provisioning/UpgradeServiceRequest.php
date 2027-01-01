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

namespace App\Http\Requests\Provisioning;

use App\DTO\Store\UpgradeDTO;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpgradeServiceRequest extends FormRequest
{
    public function authorize()
    {
        return $this->service->product !== null && $this->service->product->getUpgradeProducts()->isNotEmpty();
    }

    public function rules()
    {
        return [
            'product_id' => 'required|integer|exists:products,id',
            'type' => ['required', Rule::in([UpgradeDTO::MODE_INVOICE, UpgradeDTO::MODE_NO_INVOICE])],
        ];
    }
}
