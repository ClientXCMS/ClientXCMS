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

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * @OA\Schema(
 *     title="StoreInvoiceRequest",
 *     description="Request body for storing invoices",
 *
 *     @OA\Property(
 *         property="customer_id",
 *         type="integer",
 *         description="The ID of an existing customer, not a deleted one"
 *     ),
 *     @OA\Property(
 *         property="currency",
 *         type="string",
 *         description="The currency of the invoice"
 *     )
 * )
 */
class StoreInvoiceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['required', Rule::exists('customers', 'id')->withoutTrashed()],
            'currency' => 'required|string|max:10',
        ];
    }
}
