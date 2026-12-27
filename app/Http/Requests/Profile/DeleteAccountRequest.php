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

namespace App\Http\Requests\Profile;

use App\Rules\Valid2FACodeRule;
use Illuminate\Foundation\Http\FormRequest;

class DeleteAccountRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return auth('web')->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'password' => ['required', 'string', 'current_password:web'],
            'confirm_deletion' => ['required', 'accepted'],
        ];

        // If 2FA is enabled, require 2FA code
        if ($this->user('web')->twoFactorEnabled()) {
            $rules['2fa_code'] = [
                'required',
                'string',
                Valid2FACodeRule::forAccount($this->user('web')),
            ];
        }

        return $rules;
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.current_password' => __('client.profile.delete.invalid_password'),
            'confirm_deletion.accepted' => __('client.profile.delete.must_confirm'),
            '2fa_code.required' => __('client.profile.delete.2fa_required'),
        ];
    }
}
