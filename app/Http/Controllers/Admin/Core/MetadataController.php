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

namespace App\Http\Controllers\Admin\Core;

use App\Http\Requests\Admin\Metadata\UpdateMetadataRequest;

class MetadataController
{
    public function update(UpdateMetadataRequest $request)
    {
        staff_aborts_permission('admin.manage_metadata');
        $model = $request->model;
        $modelId = $request->model_id;
        $metadata = $request->validated();
        if (class_exists($model)) {
            $model = $model::find($modelId);
            if ($model && method_exists($model, 'syncMetadata')) {
                if ($model instanceof \App\Models\Admin\Admin) {
                    abort_unless((bool) auth('admin')->user()?->role?->is_admin, 403);
                }
                // Credential-like keys (2FA, social login, tokens...) are never added, changed or removed from this
                // form, and the other keys are updated one by one instead of wiping everything first.
                $submitted = array_combine($metadata['metadata_key'] ?? [], $metadata['metadata_value'] ?? []);
                $reserved = fn ($key) => \App\Models\Metadata::isHiddenFromSerialization((string) $key);
                foreach ($model->metadata()->get() as $row) {
                    if (! $reserved($row->key) && ! array_key_exists($row->key, $submitted)) {
                        $model->detachMetadata($row->key);
                    }
                }
                foreach ($submitted as $key => $value) {
                    if ((string) $key !== '' && ! $reserved($key)) {
                        $model->attachMetadata((string) $key, $value);
                    }
                }

                return back()->with('success', __('admin.metadata.updated'));
            }

            return back()->with('error', 'Model not found');
        }
    }
}
