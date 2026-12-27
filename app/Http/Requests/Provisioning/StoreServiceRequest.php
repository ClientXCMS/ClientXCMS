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

namespace App\Http\Requests\Provisioning;

use App\Models\Billing\ConfigOption;
use App\Models\Store\Product;
use App\Services\Store\RecurringService;
use App\Traits\PricingRequestTrait;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreServiceRequest extends FormRequest
{
    use PricingRequestTrait;

    private ?Collection $productOptions = null;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {

        $types = app('extension')->getProductTypes()->keys()->merge(['none'])->toArray();
        $billing = app(RecurringService::class)->getRecurringTypes();

        return array_merge([
            'name' => ['required', 'string', 'max:255'],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')],
            'type' => ['required', 'string', 'max:255', Rule::in($types)],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')],
            'billing' => ['required', 'string', 'max:255', Rule::in($billing)],
            'currency' => ['required', 'string', 'max:255', Rule::in(array_keys(currencies()->toArray()))],
            'server_id' => ['nullable', 'integer', Rule::exists('servers', 'id')],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'max_renewals' => ['nullable', 'integer', 'min:1'],
            'description' => ['nullable', 'string'],
        ], $this->pricingRules(), $this->productOptions()->mapWithKeys(fn (ConfigOption $option) => ['options.'.$option->key => $option->validate()])->all());
    }

    public function attributes(): array
    {
        return $this->productOptions()->mapWithKeys(fn (ConfigOption $option) => ['options.'.$option->key => $option->name])->all();
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($this->productOptions() as $option) {
                $value = $this->input('options.'.$option->key);
                if ($value && ! $option->pricedBy((string) $value)->isPricedIn($this->input('currency'))) {
                    $validator->errors()->add('options.'.$option->key, __('provisioning.admin.configoptions_services.no_price', ['option' => $option->name, 'currency' => $this->input('currency')]));
                }
            }
        }];
    }

    /** @return Collection<int, ConfigOption> */
    private function productOptions(): Collection
    {
        $productId = $this->input('product_id');

        return $this->productOptions ??= (is_int($productId) ? Product::find($productId)?->configoptions()->get() : null) ?? collect();
    }

    /** A list is left as it is for the rules to refuse: cast to a number, it would name the first record. */
    private function chosenId(string $field): mixed
    {
        $value = $this->input($field);

        return $value == 'none' ? null : (is_array($value) ? $value : (int) $value);
    }

    protected function prepareForValidation()
    {
        $pricing = $this->input('pricing', []);
        $billing = $this->input('billing');
        $convertedPricing = $this->prepareForPricing($pricing);

        $this->merge([
            'server_id' => $this->chosenId('server_id'),
            'product_id' => $this->chosenId('product_id'),
            'pricing' => $convertedPricing,
        ]);
        if (is_numeric($this->input('max_renewals')) && (float) $this->input('max_renewals') === 0.0) {
            $this->merge(['max_renewals' => null]);
        }
        if ($billing === 'onetime') {
            $this->merge([
                'expires_at' => null,
            ]);
        }
    }
}
