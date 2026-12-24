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
