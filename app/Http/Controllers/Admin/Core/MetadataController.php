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
use App\Rules\SafeUrl;
use Illuminate\Validation\ValidationException;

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

    // Store links that the themes print into an href.
    private const LINK_KEYS = ['group_url', 'basket_url', 'personalized_product_url'];

    // The database compares keys ignoring case, accents and trailing spaces: a new key must be canonical so a lookalike never reaches a reserved row.
    private const NEW_KEY_FORMAT = '/^[a-z0-9_]+\z/';

    public function update(UpdateMetadataRequest $request)
    {
        staff_aborts_permission('admin.manage_metadata');
        $metadata = $request->validated();
        $class = ltrim((string) $request->model, '\\');
        abort_unless(in_array($class, self::ALLOWED_MODELS, true), 403);

        $model = $class::find($request->model_id);
        if (! $model) {
            return back()->with('error', __('admin.metadata.model_not_found'));
        }

        $fullAdmin = (bool) auth('admin')->user()?->role?->is_admin;
        // Staff accounts' metadata (2FA state, trusted IPs) is reserved to full administrators, own account included.
        abort_if($model instanceof Admin && ! $fullAdmin, 403);

        $values = array_combine($metadata['metadata_key'] ?? [], $metadata['metadata_value'] ?? []);
        $existing = $model->metadata()->pluck('key')->all();
        foreach (array_keys($values) as $key) {
            $key = (string) $key;
            if ($key !== '' && ! in_array($key, $existing, true) && ! preg_match(self::NEW_KEY_FORMAT, $key)) {
                return back()->with('error', __('admin.metadata.invalid_key'));
            }
        }
        $this->_saveEditableMetadata($model, $values, $fullAdmin);

        return back()->with('success', __('admin.metadata.updated'));
    }

    /**
     * Security: credential keys (2fa_*, social login, autologin, secrets, tokens, passwords) are never added,
     * changed or removed from this form, whoever submits it. Limited staff submitting one is refused outright;
     * for a full admin it is ignored. Other keys are updated one by one instead of wiping everything first.
     */
    private function _saveEditableMetadata($model, array $values, bool $fullAdmin): void
    {
        $submitted = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if ($key === '') {
                continue;
            }
            if (Metadata::isHiddenFromSerialization($key)) {
                abort_unless($fullAdmin, 403);

                continue;
            }
            if (! Metadata::isEditableByCurrentStaff($key)) {
                continue;
            }
            if (in_array($key, self::LINK_KEYS, true) && ! SafeUrl::isSafe($value)) {
                throw ValidationException::withMessages(['metadata_value' => __('validation.url', ['attribute' => $key])]);
            }
            $submitted[$key] = $value;
        }
        foreach ($model->metadata()->get() as $row) {
            if (! Metadata::isHiddenFromSerialization($row->key) && Metadata::isEditableByCurrentStaff($row->key) && ! array_key_exists($row->key, $submitted)) {
                $model->detachMetadata($row->key);
            }
        }
        foreach ($submitted as $key => $value) {
            $model->attachMetadata($key, $value);
        }
    }
}
