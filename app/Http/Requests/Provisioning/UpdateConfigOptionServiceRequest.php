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

use App\Traits\PricingRequestTrait;
use Illuminate\Foundation\Http\FormRequest;

class UpdateConfigOptionServiceRequest extends FormRequest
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
        return array_merge([
            'value' => 'required',
            'config_option_id' => 'required|exists:config_options,id',
            'expires_at' => 'nullable|date',
        ], $this->pricingRules());
    }

    protected function prepareForValidation()
    {
        $pricing = $this->input('pricing', []);
        $convertedPricing = $this->prepareForPricing($pricing);
        $this->merge([
            'pricing' => $convertedPricing,
        ]);
    }
}
