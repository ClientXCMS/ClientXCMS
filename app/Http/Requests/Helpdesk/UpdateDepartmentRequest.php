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

namespace App\Http\Requests\Helpdesk;

use App\Services\Account\AccountEditService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDepartmentRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'required|string|max:255|'.AccountEditService::NO_ANGLE_BRACKETS_RULE,
            'description' => 'required|string|max:1000',
            'icon' => ['required', 'string', 'max:255', 'regex:/^[\w\s-]+$/'],
            'sla_first_response_minutes' => 'nullable|integer|min:0',
            'sla_resolution_minutes' => 'nullable|integer|min:0',
        ];
    }

    public function update()
    {
        $department = $this->route('department');
        $department->update($this->validated());

        return $department;
    }
}
