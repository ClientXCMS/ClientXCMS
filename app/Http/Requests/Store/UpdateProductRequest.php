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

namespace App\Http\Requests\Store;

use App\Models\Store\Pricing;
use App\Rules\MaxBytes;
use App\Services\Content\SafeHtml;
use App\Services\Store\PricingService;
use App\Services\Store\ServiceNature;
use App\Traits\PricingRequestTrait;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @OA\Schema(
 *     schema="ShopProductRequest",
 *     title="Shop Product Request",
 *     description="Payload to create or update a product with associated pricing definitions",
 *     required={"name", "status", "group_id", "stock", "type"},
 *
 *     @OA\Property(property="name", type="string", example="VPS SSD 2 vCPU"),
 *     @OA\Property(property="description", type="string", example="High performance VPS with SSD storage"),
 *     @OA\Property(property="status", type="string", enum={"active", "hidden", "unreferenced"}, example="active"),
 *     @OA\Property(property="group_id", type="integer", example=1),
 *     @OA\Property(property="stock", type="integer", example=20),
 *     @OA\Property(property="type", type="string", example="vps"),
 *     @OA\Property(property="pinned", type="boolean", example=true),
 *     @OA\Property(property="service_nature", type="string", enum={"online", "human"}, default="online", description="Service provided online, or by a person: it decides the VAT of an individual"),
 *     @OA\Property(
 *         property="pricing",
 *         type="array",
 *         description="Array of pricing definitions for the product",
 *
 *         @OA\Items(ref="#/components/schemas/ShopPricing")
 *     ),
 *
 *     @OA\Property(
 *         property="image",
 *         type="string",
 *         format="binary",
 *         description="Product image file (jpeg, png, jpg, gif, svg)",
 *         nullable=true
 *     ),
 *     @OA\Property(
 *         property="remove_image",
 *         type="string",
 *         enum={"true", "false"},
 *         description="Flag to remove existing product image",
 *         example="false"
 *     )
 * )
 */
class UpdateProductRequest extends FormRequest
{
    use PricingRequestTrait;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        if (auth('admin')->check()) {
            return staff_has_permission(\App\Models\Admin\Permission::MANAGE_PRODUCTS);
        }

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $types = app('extension')->getProductTypes()->keys()->merge(['none'])->toArray();

        return array_merge([
            'name' => 'string|max:255',
            'description' => ['string', new MaxBytes],
            'status' => 'string|in:active,hidden,unreferenced',
            'group_id' => 'integer|exists:groups,id',
            'stock' => 'integer',
            'type' => ['string', Rule::in($types)],
            'pinned' => 'nullable|boolean',
            ServiceNature::KEY => ServiceNature::rules(),
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'remove_image' => 'nullable|string|in:true,false',
            'product_descriptions' => 'nullable|array|max:100',
            'product_descriptions_present' => 'nullable|boolean',
            'product_descriptions.*.id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'product_descriptions.*.text' => 'required_with:product_descriptions|string|max:1000',
            'product_descriptions.*.icon' => ['nullable', 'string', 'max:100', 'regex:/^bi bi-[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'product_description_translations' => 'nullable|array',
            'product_description_translations.*' => 'array|max:100',
            'product_description_translations.*.*' => 'nullable|string|max:1000',
        ], $this->pricingRules());
    }

    protected function prepareForValidation()
    {
        $pricing = $this->input('pricing', []);

        $convertedPricing = $this->prepareForPricing($pricing);

        $this->merge([
            'pricing' => $convertedPricing,
            'pinned' => $this->pinned == 'true' ? '1' : '0',
        ]);

        // Admin product cards render the description without escaping. Only
        // touch it when it was sent: adding the key would fail its own rules.
        if ($this->has('description')) {
            $this->merge(['description' => app(SafeHtml::class)->sanitize($this->input('description'))]);
        }
    }

    public function update()
    {
        $product = $this->product;
        $requestData = $this->validated();
        $validated = $this->only(['name', 'description', 'status', 'group_id', 'stock', 'type', 'pinned']);
        $product->update($validated);
        if (($nature = ServiceNature::chosen($requestData)) !== null) {
            $product->setServiceNature($nature);
        }
        $pricing = Pricing::where('related_id', $product->id)->where('related_type', 'product')->first();
        if ($pricing == null) {
            $pricing = new Pricing;
            $pricing->related_id = $product->id;
            $pricing->related_type = 'product';
        }
        $pricing->updateFromArray($this->only('pricing'));
        if ($this->file('image') != null) {
            if ($product->image != null) {
                \Storage::delete($product->image);
            }
            $filename = $product->id.'.'.$this->file('image')->guessExtension();
            $this->file('image')->storeAs('public'.DIRECTORY_SEPARATOR.'products', $filename);
            $product->image = 'products/'.$filename;
            $product->save();
        }
        if ($this->remove_image == 'true' && $product->image != null) {
            \Storage::delete($product->image);
            $product->image = null;
            $product->save();
        }
        PricingService::forgot();
        if ($this->boolean('product_descriptions_present')) {
            $product->syncProductDescriptions(
                $requestData['product_descriptions'] ?? [],
                $requestData['product_description_translations'] ?? []
            );
        }

        return $product;
    }
}
