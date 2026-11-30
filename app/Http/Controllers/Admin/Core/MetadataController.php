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
use App\Models\Admin\Admin;
use App\Models\Metadata;

class MetadataController
{
    /**
     * Models whose admin pages offer the metadata editor. Any other class is refused.
     */
    public const ALLOWED_MODELS = [
        \App\Models\Account\Customer::class,
        Admin::class,
        \App\Models\Billing\Invoice::class,
        \App\Models\Billing\InvoiceItem::class,
        \App\Models\Provisioning\Service::class,
        \App\Models\Provisioning\Server::class,
        \App\Models\Provisioning\SubdomainHost::class,
        \App\Models\Store\Product::class,
        \App\Models\Store\Group::class,
        \App\Models\Store\Coupon::class,
        \App\Models\Personalization\MenuLink::class,
    ];

    public function update(UpdateMetadataRequest $request)
    {
        staff_aborts_permission('admin.manage_metadata');
        $metadata = $request->validated();
        $class = ltrim((string) $request->model, '\\');
        abort_unless(in_array($class, self::ALLOWED_MODELS, true), 403);

        $model = $class::find($request->model_id);
        if (! $model) {
            return back()->with('error', 'Model not found');
        }

        $actor = auth('admin')->user();
        $fullAdmin = (bool) $actor?->role?->is_admin;
        // Another staff account's metadata (2FA state, trusted IPs) is not for limited staff.
        abort_if($model instanceof Admin && ! $fullAdmin && $model->id !== $actor?->id, 403);

        $values = array_combine($metadata['metadata_key'] ?? [], $metadata['metadata_value'] ?? []);
        if (! $fullAdmin) {
            // Credential keys (2fa_*, trusted IPs, autologin, secrets, tokens, passwords) are neither
            // shown to nor writable by limited staff, and a save must not wipe them.
            foreach (array_keys($values) as $key) {
                abort_if(Metadata::isHiddenFromSerialization((string) $key), 403);
            }
            $values += $model->metadata()->get()
                ->filter(fn (Metadata $meta) => Metadata::isHiddenFromSerialization($meta->key))
                ->pluck('value', 'key')
                ->all();
        }
        $model->syncMetadata($values);

        return back()->with('success', __('admin.metadata.updated'));
    }
}
