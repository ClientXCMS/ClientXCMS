<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Http\Requests\Billing;

use App\Contracts\Store\ProductTypeInterface;
use App\Models\Store\Product;
use App\Services\Store\ServiceNature;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @OA\Schema(
 *     title="InvoiceDraftRequest",
 *     description="Invoice draft request",
 *     type="object",
 *     required={"name", "description", "unit_price_ttc", "unit_setup_ttc", "quantity", "related_id", "related"},
 *
 *     @OA\Property(property="name", type="string", maxLength=255),
 *     @OA\Property(property="description", type="string", maxLength=1000),
 *     @OA\Property(property="unit_price_ttc", type="number", format="float"),
 *     @OA\Property(property="unit_setup_ttc", type="number", format="float"),
 *     @OA\Property(property="quantity", type="integer", minimum=1),
 *     @OA\Property(property="related_id", type="integer"),
 *     @OA\Property(property="related", type="string", enum={"product", "service", "custom_item"}),
 *     @OA\Property(property="billing", type="string"),
 *     @OA\Property(property="service_nature", type="string", enum={"online", "human"}, description="Decides the VAT of an individual. By default, the nature of the product or of the service"),
 * )
 */
class InvoiceDraftRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'unit_price_ttc' => 'required|numeric|min:0',
            'unit_setup_ttc' => 'required|numeric|min:0',
            'quantity' => 'required|integer|min:1',
            'related_id' => 'required|int',
            'related' => 'required|string|in:product,service,custom_item',
            'billing' => ['nullable', 'string'],
            ServiceNature::KEY => ServiceNature::rules(),
        ];
        if ($this->related_id && $this->related == 'product') {
            $rules['related_id'] = 'exists:products,id';
            $product = Product::find($this->related_id);
            if ($product) {
                /** @var ProductTypeInterface $productType */
                $productType = $product->productType();
                if ($productType->data($product) !== null) {
                    $rules = array_merge($rules, $productType->data($product)->validate());
                }
                $configOptions = $product->configoptions()->orderBy('sort_order')->get();
                foreach ($configOptions as $configOption) {
                    $rules['options.'.$configOption->key] = $configOption->validate();
                }
            }
        } elseif ($this->related_id && $this->related == 'service') {
            $rules['related_id'] = 'exists:services,id';
        }

        return $rules;
    }

    public function failedValidation(Validator $validator)
    {
        \Session::flash('error', collect($validator->errors())->map(function ($item) {
            return $item[0];
        })->implode('<br>'));

        return parent::failedValidation($validator);
    }
}
