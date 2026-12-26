<?php

namespace App\Models\Account;

use App\Models\Provisioning\Service;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;

class CustomerAccountAccess extends Model
{
    use HasFactory;

    public const SERVICE_PERMISSIONS = [
        'service.show',
        'service.name',

        'service.renew',
        'service.upgrade',
        'service.options',
        'service.billing',
        'service.cancel',
    ];

    public const INVOICE_PERMISSIONS = [
        'invoice.show',
        'invoice.pay',
        'invoice.download',
        'invoice.balance',
    ];

    public const SERVICE_PERMISSIONS_REQUIRING_INVOICES = [
        'service.renew',
        'service.upgrade',
    ];

    public const PERMISSIONS = [
        'service.show',
        'service.renew',
        'service.upgrade',
        'service.options',
        'service.billing',
        'service.name',
        'service.cancel',
        'invoice.show',
        'invoice.pay',
        'invoice.download',
        'invoice.balance',
    ];

    protected $fillable = [
        'owner_customer_id',
        'sub_customer_id',
        'created_by_customer_id',
        'permissions',
        'all_services',
    ];

    protected $casts = [
        'permissions' => 'array',
        'all_services' => 'boolean',
    ];

    public function owner()
    {
        return $this->belongsTo(Customer::class, 'owner_customer_id')->withTrashed();
    }

    public function subCustomer()
    {
        return $this->belongsTo(Customer::class, 'sub_customer_id')->withTrashed();
    }

    public function services()
    {
        return $this->belongsToMany(Service::class, 'customer_account_access_service')->withTimestamps();
    }

    /**
     * Restrict a query on customer_account_accesses to owners that are neither banned nor suspended.
     */
    public static function whereOwnerNotBlocked($query)
    {
        return $query->whereNotExists(function ($blocked) {
            $blocked->selectRaw('1')
                ->from('metadata')
                ->where('metadata.model_type', (new Customer)->getMorphClass())
                ->whereColumn('metadata.model_id', 'customer_account_accesses.owner_customer_id')
                ->whereIn('metadata.key', ['banned', 'suspended']);
        });
    }

    /**
     * Permissions that can be shared on services of these product types: those of the core, then the ones their modules
     * declare in PanelProvisioningInterface::permissions(), as "module.action" => label.
     *
     * @param  iterable<string>  $types
     * @return list<string>
     */
    public static function servicePermissions(iterable $types): array
    {
        $declared = [];
        foreach ($types as $type) {
            try {
                $permissions = app('extension')->getProductTypes()->get($type)?->panel()?->permissions() ?? [];
            } catch (\Throwable $e) {
                report($e);

                continue;
            }
            foreach ($permissions as $permission => $label) {
                $permission = is_int($permission) ? $label : $permission;
                // The "service" and "invoice" permissions belong to the core.
                if (is_string($permission) && preg_match('/^(?!service\.|invoice\.)[a-z0-9_-]+(\.[a-z0-9_-]+)+$/iD', $permission)) {
                    $declared[$permission] = (string) $label;
                }
            }
        }
        self::nameModulePermissions($declared);

        return [...self::SERVICE_PERMISSIONS, ...array_keys($declared)];
    }

    /**
     * The sharing pages, those of the themes included, read every label in the "permissions" language file.
     */
    private static function nameModulePermissions(array $labels): void
    {
        $lines = collect($labels)->mapWithKeys(fn (string $label, string $permission) => ['permissions.subusers.'.str_replace('.', '_', $permission) => $label])->all();
        Lang::load('*', 'permissions', Lang::getLocale());
        Lang::addLines($lines, Lang::getLocale());
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions ?? [], true);
    }

    public function allowsService(Service $service, string $permission): bool
    {
        if ($service->customer_id !== $this->owner_customer_id || ! $this->hasPermission($permission)) {
            return false;
        }

        return $this->all_services || $this->services()->whereKey($service->id)->exists();
    }
}
