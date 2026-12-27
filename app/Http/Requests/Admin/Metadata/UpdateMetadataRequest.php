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

namespace App\Http\Requests\Admin\Metadata;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMetadataRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'metadata_key.*' => 'required|string|max:100',
            'metadata_value.*' => 'nullable|string|max:65535',
            'model' => 'required|string|max:100',
            'model_id' => 'required|integer',
        ];
    }

    public function getRedirectUrl()
    {
        return $this->redirector->getUrlGenerator()->previous();
    }
}
