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

namespace App\Http\Requests\Admin\Staff;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStaffRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return staff_has_permission(\App\Models\Admin\Permission::MANAGE_STAFF);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'firstname' => 'required|string|max:255',
            'lastname' => 'required|string|max:255',
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('admins', 'email')->ignore($this->id)],
            'password' => ['nullable', 'string', \Illuminate\Validation\Rules\Password::defaults()],
            'expires_at' => 'nullable|date',
            'username' => 'required|string|max:255',
            'signature' => 'nullable|string|max:255',
            'role_id' => 'required|exists:roles,id',
            'locale' => ['required', Rule::in(array_keys(\App\Services\Core\LocaleService::getLocalesNames()))],
        ];
    }
}
