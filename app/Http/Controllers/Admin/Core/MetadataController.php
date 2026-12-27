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
use App\Models\Admin\Permission;
use App\Models\Metadata;
use App\Rules\SafeUrl;
use Illuminate\Validation\ValidationException;

class MetadataController
{
    /**
     * Models whose admin pages offer the metadata editor, with the permission that manages them. Any other class is refused.
     */
    public const ALLOWED_MODELS = [
        \App\Models\Account\Customer::class => Permission::MANAGE_CUSTOMERS,
        Admin::class => Permission::MANAGE_STAFF,
        \App\Models\Billing\Invoice::class => Permission::MANAGE_INVOICES,
        \App\Models\Billing\InvoiceItem::class => Permission::MANAGE_INVOICES,
        \App\Models\Provisioning\Service::class => Permission::MANAGE_SERVICES,
        \App\Models\Provisioning\Server::class => Permission::MANAGE_SERVERS,
        \App\Models\Provisioning\SubdomainHost::class => Permission::MANAGE_SUBDOMAINS_HOSTS,
        \App\Models\Store\Product::class => Permission::MANAGE_PRODUCTS,
        \App\Models\Store\Group::class => Permission::MANAGE_GROUPS,
        \App\Models\Store\Coupon::class => Permission::MANAGE_COUPONS,
        \App\Models\Personalization\MenuLink::class => Permission::MANAGE_PERSONALIZATION,
    ];

    // Store links that the themes print into an href.
    private const LINK_KEYS = ['group_url', 'basket_url', 'personalized_product_url'];

    // Credentials that this form alone can set: a full administrator writes them, nobody reads them back.
    public const WRITE_ONLY_KEYS = [\App\Models\Provisioning\Server::class => ['sso_key']];

    // The database compares keys ignoring case, accents and trailing spaces: a new key must be canonical so a lookalike never reaches a reserved row.
    private const NEW_KEY_FORMAT = '/^[a-z0-9_]+\z/';

    // A full administrator writes every other key: theirs may follow the spelling of an extension, in printable ASCII.
    private const NEW_KEY_FORMAT_OF_FULL_ADMIN = '/^[ -~]*[!-~]\z/';

    public static function canEdit(string $model): bool
    {
        return array_key_exists($model, self::ALLOWED_MODELS)
            && staff_has_permission(Permission::MANAGE_METADATA)
            && staff_has_permission(self::ALLOWED_MODELS[$model]);
    }

    public function update(UpdateMetadataRequest $request)
    {
        staff_aborts_permission(Permission::MANAGE_METADATA);
        $class = ltrim((string) $request->model, '\\');
        abort_unless(self::canEdit($class), 403);
        $metadata = $request->validated();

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
            if ($key !== '' && ! in_array($key, $existing, true) && ! preg_match($fullAdmin ? self::NEW_KEY_FORMAT_OF_FULL_ADMIN : self::NEW_KEY_FORMAT, $key)) {
                return back()->with('error', __($fullAdmin ? 'admin.metadata.invalid_key_full_admin' : 'admin.metadata.invalid_key'));
            }
        }
        $refused = $this->_saveEditableMetadata($model, $values, $fullAdmin);

        return $refused === []
            ? back()->with('success', __('admin.metadata.updated'))
            : back()->with('warning', __('admin.metadata.protected_keys', ['keys' => implode(', ', $refused)]));
    }

    /**
     * Security: credential keys (2fa_*, social login, autologin, secrets, tokens, passwords) are never added,
     * changed or removed from this form, whoever submits it. Limited staff submitting one is refused outright;
     * for a full admin it is ignored and named in the answer. Other keys are updated one by one instead of wiping everything first.
     *
     * @return list<string> the submitted keys that were not saved
     */
    private function _saveEditableMetadata($model, array $values, bool $fullAdmin): array
    {
        $submitted = $refused = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if ($key === '') {
                continue;
            }
            if (Metadata::isHiddenFromSerialization($key)) {
                abort_unless($fullAdmin, 403);
                if (! in_array($key, self::WRITE_ONLY_KEYS[$model::class] ?? [], true)) {
                    $refused[] = $key;
                } elseif (filled($value)) {
                    $model->attachMetadata($key, $value);
                } else {
                    $model->detachMetadata($key);
                }

                continue;
            }
            if (! Metadata::isEditableByCurrentStaff($key, $model::class)) {
                continue;
            }
            if (in_array(strtolower($key), self::LINK_KEYS, true) && ! SafeUrl::isSafe($value)) {
                throw ValidationException::withMessages(['metadata_value' => __('validation.url', ['attribute' => $key])]);
            }
            $submitted[$key] = $value;
        }
        foreach ($model->metadata()->get() as $row) {
            if (! Metadata::isHiddenFromSerialization($row->key) && Metadata::isEditableByCurrentStaff($row->key, $model::class) && ! array_key_exists($row->key, $submitted)) {
                $model->detachMetadata($row->key);
            }
        }
        foreach ($submitted as $key => $value) {
            $model->attachMetadata($key, $value);
        }

        return $refused;
    }
}
