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

use App\Services\Account\AccountEditService;
use Illuminate\Foundation\Http\FormRequest;

class ProfileUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        // Use AccountEditService for common customer fields
        $rules = AccountEditService::rules(
            $this->input('country', $this->user('web')?->country ?? 'FR'),
            email: false,
            password: false,
            except: $this->user('web')?->id
        );

        unset(
            $rules['address'],
            $rules['address2'],
            $rules['city'],
            $rules['zipcode'],
            $rules['region'],
            $rules['country'],
            $rules['company_name'],
            $rules['billing_details'],
        );

        return $rules;
    }
}
