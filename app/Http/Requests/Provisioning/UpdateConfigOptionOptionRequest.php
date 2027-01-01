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

use App\Rules\PricingValidation;
use App\Traits\PricingRequestTrait;
use Illuminate\Foundation\Http\FormRequest;

class UpdateConfigOptionOptionRequest extends FormRequest
{
    use PricingRequestTrait;

    public function authorize()
    {
        if (auth('admin')->check()) {
            return staff_has_permission(\App\Models\Admin\Permission::MANAGE_CONFIGOPTIONS);
        }

        return true;
    }

    public function rules()
    {
        return [
            'options' => 'required|array',
            'options.*.friendly_name' => 'required|string',
            'options.*.value' => 'required|string',
            'options.*.hidden' => 'nullable|boolean',
            'options.*.pricing' => [new PricingValidation],
            'options.*.pricing.*.price' => 'nullable|numeric|min:0',
            'options.*.pricing.*.setup' => 'nullable|numeric|max:255',
        ];
    }

    protected function prepareForValidation()
    {
        $options = $this->input('options', []);
        foreach ($options as $key => $option) {
            $pricing = $option['pricing'] ?? [];
            $convertedPricing = $this->prepareForPricing($pricing);
            $options[$key]['pricing'] = $convertedPricing;
        }
        $this->merge([
            'options' => $options,
        ]);
    }
}
