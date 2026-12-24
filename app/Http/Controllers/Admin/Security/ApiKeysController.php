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

namespace App\Http\Controllers\Admin\Security;

use App\Http\Controllers\Admin\AbstractCrudController;
use App\Models\ActionLog;
use App\Models\Admin\Permission;
use App\Services\Core\ApiAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;
use Laravel\Sanctum\PersonalAccessToken;

class ApiKeysController extends AbstractCrudController
{
    public static function getAbilities()
    {
        return [
            __('admin.customers.title') => [
                'customers:index' => __('global.listing'),
                'customers:store' => __('global.store'),
                'customers:show' => __('global.show'),
                'customers:update' => __('global.update'),
                'customers:delete' => __('global.delete'),
            ],
            __('global.products') => [
                'products:index' => __('global.listing'),
                'products:store' => __('global.store'),
                'products:show' => __('global.show'),
                'products:update' => __('global.update'),
                'products:delete' => __('global.delete'),
            ],
            __('admin.groups.title') => [
                'groups:index' => __('global.listing'),
                'groups:store' => __('global.store'),
                'groups:show' => __('global.show'),
                'groups:update' => __('global.update'),
                'groups:delete' => __('global.delete'),
            ],
            __('admin.products.tariff').'s' => [
                'pricings:index' => __('global.listing'),
                'pricings:store' => __('global.store'),
                'pricings:show' => __('global.show'),
                'pricings:update' => __('global.update'),
                'pricings:delete' => __('global.delete'),
            ],
            __('global.invoices') => [
                'invoices:index' => __('global.listing'),
                'invoices:store' => __('global.store'),
                'invoices:show' => __('global.show'),
                'invoices:update' => __('global.update'),
                'invoices:delete' => __('global.delete'),
            ],
            __('coupon.coupons') => [
                'coupons:index' => __('global.listing'),
                'coupons:store' => __('global.store'),
                'coupons:show' => __('global.show'),
                'coupons:update' => __('global.update'),
                'coupons:delete' => __('global.delete'),
            ],
            __('provisioning.admin.servers.title') => [
                'servers:index' => __('global.listing'),
                'servers:store' => __('global.store'),
                'servers:show' => __('global.show'),
                'servers:update' => __('global.update'),
                'servers:delete' => __('global.delete'),
                'servers:test' => __('global.test'),
            ],
            __('provisioning.admin.subdomains_hosts.title') => [
                'subdomains:index' => __('global.listing'),
                'subdomains:store' => __('global.store'),
                'subdomains:show' => __('global.show'),
                'subdomains:update' => __('global.update'),
                'subdomains:delete' => __('global.delete'),
            ],
            __('helpdesk.admin.departments.title') => [
                'departments:index' => __('global.listing'),
                'departments:store' => __('global.store'),
                'departments:show' => __('global.show'),
                'departments:update' => __('global.update'),
                'departments:delete' => __('global.delete'),
            ],
            __('global.tickets') => [
                'tickets:index' => __('global.listing'),
                'tickets:store' => __('global.store'),
                'tickets:show' => __('global.show'),
                'tickets:update' => __('global.update'),
                'tickets:delete' => __('global.delete'),
                'tickets:reply' => __('helpdesk.support.show.reply'),
                'tickets:close' => __('helpdesk.support.show.close'),
                'tickets:reopen' => __('helpdesk.support.show.reopen'),
            ],
            __('global.services') => [
                'services:index' => __('global.listing'),
                'services:store' => __('global.store'),
                'services:show' => __('global.show'),
                'services:update' => __('global.update'),
                'services:delete' => __('global.delete'),
                'services:suspend' => __('global.suspend'),
                'services:unsuspend' => __('global.unsuspend'),
                'services:expire' => __('global.terminate'),
            ],
            __('provisioning.admin.cancellation_reasons.title') => [
                'cancellation_reasons:index' => __('global.listing'),
                'cancellation_reasons:store' => __('global.store'),
                'cancellation_reasons:show' => __('global.show'),
                'cancellation_reasons:update' => __('global.update'),
                'cancellation_reasons:delete' => __('global.delete'),
                'cancellation_reasons:analytics' => __('provisioning.admin.cancellation_reasons.analytics.title'),
            ],
            __('actionslog.settings.title') => [
                'logs:index' => __('global.listing'),
                'logs:show' => __('global.show'),
            ],
        ];
    }

    public static function allowedAbilities(): array
    {
        return collect(self::getAbilities())->flatMap(fn (array $group) => array_keys($group))->all();
    }

    public function index(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_API_KEYS);
        $card = app('settings')->getCards()->firstWhere('uuid', 'security');
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', 'apikeys');

        return view('admin.security.apikeys.index', [
            'translatePrefix' => 'admin.api_keys',
            'routePath' => 'admin.api-keys',
            'items' => auth('admin')->user()->tokens()->get(),
            'apiAccess' => collect(ApiAccessService::SCOPES)->mapWithKeys(fn (string $scope) => [$scope => app(ApiAccessService::class)->isEnabled($scope)])->all(),
            'apiMissing' => app(ApiAccessService::class)->missingRequirements(),
            'current_card' => $card,
            'current_item' => $item,
        ]);
    }

    public function create(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_API_KEYS);
        $card = app('settings')->getCards()->firstWhere('uuid', 'security');
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', 'apikeys');
        \View::share('current_card', $card);
        \View::share('current_item', $item);

        return view('admin.security.apikeys.create', [
            'abilities' => self::getAbilities(),
            'translatePrefix' => 'admin.api_keys',
            'routePath' => 'admin.api-keys',
        ]);
    }

    public function store(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_API_KEYS);
        $validated = $request->validate([
            'name' => 'required|max:200',
            'permissions' => [new RequiredIf(! array_key_exists('is_admin', $request->all())), 'array'],
            'expires_at' => 'nullable|date|after:now',
            'is_admin' => 'nullable',
        ]);
        if (array_key_exists('is_admin', $validated)) {
            abort_if(! auth('admin')->user()->role?->is_admin, 403);
            $validated['permissions'] = ['*'];
        } else {
            $requested = array_keys($validated['permissions']);
            // The abilities are the submitted array keys, so they are checked against the offered list: the wildcard is not one of them and must not enter through here.
            abort_if(array_diff($requested, self::allowedAbilities()) !== [], 403);
            $validated['permissions'] = array_merge($requested, ['health', 'license']);
        }
        $expiresAt = isset($validated['expires_at']) ? Carbon::parse($validated['expires_at']) : null;
        $token = auth('admin')->user()->createToken($validated['name'], $validated['permissions'], $expiresAt);
        $this->logToken(ActionLog::RESOURCE_CREATED, $token->accessToken);

        return redirect()->route('admin.api-keys.index')->with('success', __('admin.api_keys.created', ['name' => $validated['name'], 'key' => $token->plainTextToken]));
    }

    public function updateAccess(Request $request)
    {
        staff_aborts_permission(Permission::MANAGE_API_KEYS);
        $validated = $request->validate([
            'scope' => ['required', Rule::in(ApiAccessService::SCOPES)],
            'enabled' => 'required|boolean',
        ]);
        app(ApiAccessService::class)->setEnabled($validated['scope'], (bool) $validated['enabled']);

        return redirect()->route('admin.api-keys.index')->with('success', __('admin.api_keys.access.updated'));
    }

    public function destroy($id)
    {
        staff_aborts_permission(Permission::MANAGE_API_KEYS);
        $token = auth('admin')->user()->tokens()->findOrFail($id);
        $token->delete();
        $this->logToken(ActionLog::RESOURCE_DELETED, $token);

        return redirect()->route('admin.api-keys.index')->with('success', __($this->flashs['deleted']));
    }

    public function rotate($id)
    {
        staff_aborts_permission(Permission::MANAGE_API_KEYS);
        $token = auth('admin')->user()->tokens()->findOrFail($id);
        if (in_array('*', (array) $token->abilities, true)) {
            abort_if(! auth('admin')->user()->role?->is_admin, 403);
        }
        $expiresAt = $token->expires_at;
        if ($expiresAt?->isPast()) {
            $expiresAt = now()->addSeconds((int) $token->created_at->diffInSeconds($expiresAt));
        }
        $newToken = auth('admin')->user()->createToken($token->name, $token->abilities, $expiresAt);
        $token->delete();
        $this->logToken(ActionLog::RESOURCE_DELETED, $token);
        $this->logToken(ActionLog::RESOURCE_CREATED, $newToken->accessToken);

        return redirect()->route('admin.api-keys.index')->with('success', __('admin.api_keys.created', ['name' => $token->name, 'key' => $newToken->plainTextToken]));
    }

    // Name and abilities only: the token value is never written to the log.
    private function logToken(string $action, PersonalAccessToken $token): void
    {
        ActionLog::log($action, PersonalAccessToken::class, $token->id, auth('admin')->id(), null, ['name' => $token->name, 'abilities' => $token->abilities]);
    }
}
