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

namespace App\Traits;

use App\Rules\PricingValidation;

trait PricingRequestTrait
{
    private function pricingRules(bool $required = true): array
    {
        if (str_contains($this->route()->uri, 'api')) {
            return [];
        }
        $rules = [];
        $pricing = $this->input('pricing');
        if ($required) {
            $rules['pricing'] = [new PricingValidation];
        }
        if ($pricing) {
            foreach ($pricing as $key => $value) {
                $rules['pricing.'.$key.'.price'] = 'nullable|numeric|min:0';
                $rules['pricing.'.$key.'.setupfee'] = 'nullable|numeric|max:255';
            }
        }

        return $rules;
    }

    private function prepareForPricing(mixed $pricing)
    {
        $convertedPricing = [];
        foreach (is_array($pricing) ? $pricing : [] as $key => $value) {
            $convertedPricing[$key]['price'] = isset($value['price']) ? str_replace(',', '.', $value['price']) : null;
            // A form without the setup fees says nothing about them, unlike a fee left empty.
            if (is_array($value) && array_key_exists('setup', $value)) {
                $convertedPricing[$key]['setup'] = isset($value['setup']) ? str_replace(',', '.', $value['setup']) : null;
            }
        }

        return $convertedPricing;
    }
}
