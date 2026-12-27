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
use Illuminate\Validation\ValidationException;

class MetadataController
{
    /**
     * Models whose admin pages offer the metadata editor, with the permission that manages them.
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

    // The database compares keys ignoring case, accents and trailing spaces: a new key is canonical so that it names one row only.
    private const NEW_KEY_FORMAT = '/^[a-z0-9_]+\z/';

    // A full administrator also writes the keys that an extension spells its own way, in printable ASCII.
    private const NEW_KEY_FORMAT_OF_FULL_ADMIN = '/^[ -~]*[!-~]\z/';

    // The one credential that is typed in this editor: a full administrator reads and writes it.
    private const TYPED_CREDENTIAL = 'sso_key';

    public static function canEdit(string $model): bool
    {
        return array_key_exists($model, self::ALLOWED_MODELS)
            && staff_has_permission(Permission::MANAGE_METADATA)
            && staff_has_permission(self::ALLOWED_MODELS[$model])
            && ($model !== Admin::class || self::isFullAdmin());
    }

    /**
     * The sign-in data is written by its own pages, whatever the role.
     */
    public static function isShown(string $key): bool
    {
        return ! Metadata::isHiddenFromSerialization($key)
            || (self::isFullAdmin() && strtolower($key) === self::TYPED_CREDENTIAL);
    }

    public static function canWrite(string $key, string $model): bool
    {
        return self::isShown($key)
            && Metadata::isEditableByCurrentStaff($key)
            && (self::isFullAdmin() || ! Metadata::isReserved($key, $model));
    }

    private static function isFullAdmin(): bool
    {
        return (bool) auth('admin')->user()?->role?->is_admin;
    }

    public function update(UpdateMetadataRequest $request)
    {
        $class = ltrim((string) $request->model, '\\');
        abort_unless(self::canEdit($class), 403);
        $metadata = $request->validated();
        $model = $class::find($request->model_id);
        if (! $model) {
            return back()->with('error', 'Model not found');
        }
        $this->syncWritableMetadata($model, array_combine($metadata['metadata_key'] ?? [], $metadata['metadata_value'] ?? []));

        return back()->with('success', __('admin.metadata.updated'));
    }

    /**
     * Saves the submitted keys like syncMetadata(), and leaves the keys that the staff member does not write as they are.
     */
    private function syncWritableMetadata($model, array $values): void
    {
        $rows = $model->metadata()->get()->filter(fn (Metadata $row) => self::canWrite($row->key, $model::class));
        $values = array_filter($values, fn ($key) => self::canWrite((string) $key, $model::class), ARRAY_FILTER_USE_KEY);
        $created = array_diff_key($values, $rows->pluck('value', 'key')->all());
        $format = self::isFullAdmin() ? self::NEW_KEY_FORMAT_OF_FULL_ADMIN : self::NEW_KEY_FORMAT;
        foreach (array_keys($created) as $key) {
            if (! preg_match($format, (string) $key)) {
                throw ValidationException::withMessages(['metadata_key' => __('validation.regex', ['attribute' => $key])]);
            }
        }
        foreach ($rows as $row) {
            array_key_exists($row->key, $values) ? $row->update(['value' => $values[$row->key]]) : $row->delete();
        }
        foreach ($created as $key => $value) {
            $model->metadata()->create(['key' => (string) $key, 'value' => $value]);
        }
    }
}
