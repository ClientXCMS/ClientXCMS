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

namespace App\Models;

use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $model_id
 * @property string $model_type
 * @property string $key
 * @property string|null $value
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata whereKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata whereModelId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata whereModelType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Metadata whereValue($value)
 *
 * @mixin \Eloquent
 */
class Metadata extends Model
{
    use HasFactory;

    public const CREDENTIAL_KEYS = [
        '2fa_secret',
        '2fa_recovery_codes',
        '2fa_email_code',
        '2fa_sms_code',
        'autologin_key',
        // Holds the private SSH key of a pending post-install script.
        'post_install_ssh_executor',
    ];

    // Keys that trigger an action guarded by a permission: only staff holding it may write them.
    private const PERMISSION_KEYS = [
        'must_created_manually' => Permission::DELIVER_SERVICES,
        'awaiting_delivery' => Permission::DELIVER_SERVICES,
    ];

    // Facts that the modules and the gateways trust without another check: only a full administrator edits them by hand. An extension adds its own with app('extension')->addReservedMetadataKeys().
    private const RESERVED_KEYS = [
        Service::class => [
            'vmid', 'vpsid', 'node', 'type', 'config', 'used_config', 'linked_servers', 'user_id', 'webspace_id', 'reseller_id', 'login', 'username', 'domain',
            'datastore_id', 'reselling_service_id', 'proxmox_reinstall', 'proxmox_need_reboot', 'proxmox_need_resize_disk', 'proxmox_backup_storage',
            'proxmox_reserved_addresses', 'proxmox_vmid_since', 'database_withdrawn_rights', 'openprovider_renewal_attempt', 'reselling_product',
            Service::UNSUSPENSION_DUE, Service::REFUSED_RENEWAL_KEY, Service::UNPRICED_RENEWAL_KEY, Service::REGISTRAR_MONTHS_KEY,
        ],
        Server::class => [
            'proxmox_url', 'virtualizor_cloud_url', 'network', 'storage_local', 'searchdomain', 'nameserver', 'proxmox_backup_storage', 'fingerprint',
            'accept_unverified_certificate', 'accept_reserved_address', 'accept_unencrypted_connection', 'accept_unencrypted_connection_set_by',
        ],
        Customer::class => ['stripe_customer_id', 'mollie_customer_id', 'paypal_customer_id', 'paypal_vault_id', 'live_stancer_id', 'test_stancer_id', 'default_payment_method'],
        Invoice::class => ['reselling_credited_earnings', 'reselling_resold_share', 'reselling_idempotency_data'],
        // The services that a paid line delivers.
        InvoiceItem::class => ['services'],
    ];

    // Same rule for the keys that end with a server or an order.
    private const RESERVED_PREFIXES = [
        Customer::class => 'plesk_account_',
        Invoice::class => 'binance_order_',
    ];

    // Internal sign-in state: kept from staff, but it is data about the person, so the data export keeps it.
    private const HIDDEN_PREFIXES = ['2fa_', 'social_', 'autologin_', 'signup_social'];

    private const SECRET_FRAGMENTS = ['password', 'token', 'secret', 'key', 'code'];

    // Counters and dates named after a code: no secret in them, so the data export keeps them.
    private const NOT_SECRET_KEYS = ['2fa_email_code_attempts', '2fa_email_code_expires_at', '2fa_sms_code_expires_at'];

    protected $fillable = [
        'model_type',
        'model_id',
        'key',
        'value',
    ];

    public static function isSecret(string $key): bool
    {
        $key = strtolower($key);

        return ! in_array($key, self::NOT_SECRET_KEYS, true) && (in_array($key, self::CREDENTIAL_KEYS, true) || Str::contains($key, self::SECRET_FRAGMENTS));
    }

    public static function isHiddenFromSerialization(string $key): bool
    {
        return self::isSecret($key) || Str::startsWith(strtolower($key), self::HIDDEN_PREFIXES);
    }

    public static function isReserved(string $key, string $model): bool
    {
        $key = strtolower($key);

        return in_array($key, [...self::RESERVED_KEYS[$model] ?? [], ...app('extension')->getReservedMetadataKeys($model)], true)
            || Str::startsWith($key, self::RESERVED_PREFIXES[$model] ?? []);
    }

    public static function isEditableByCurrentStaff(string $key, string $model): bool
    {
        if (self::isReserved($key, $model) && ! auth('admin')->user()?->role?->is_admin) {
            return false;
        }
        $permission = self::PERMISSION_KEYS[strtolower($key)] ?? null;

        return $permission === null || staff_has_permission($permission);
    }

    public function newCollection(array $models = []): MetadataCollection
    {
        return new MetadataCollection($models);
    }
}
