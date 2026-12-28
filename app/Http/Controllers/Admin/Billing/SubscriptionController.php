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

namespace App\Http\Controllers\Admin\Billing;

use App\Events\Resources\ResourceCreatedEvent;
use App\Http\Controllers\Admin\AbstractCrudController;
use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubscriptionController extends AbstractCrudController
{
    protected string $model = Subscription::class;

    protected string $viewPath = 'admin.billing.subscriptions';

    protected string $routePath = 'admin.subscriptions';

    protected string $translatePrefix = 'billing.admin.subscriptions';

    protected ?string $managedPermission = 'admin.manage_invoices';

    public function getIndexFilters()
    {
        return [
            'active' => __('global.states.active'),
            'pending' => __('global.states.pending'),
            'cancelled' => __('global.states.cancelled'),
        ];
    }

    public function getCreateParams()
    {
        $data = parent::getCreateParams();
        $data['customers'] = Customer::all()->pluck('email', 'id')->toArray();
        $data['step'] = request()->has('customer_id') ? 2 : 1;
        if ($data['step'] == 2) {
            $customerId = (int) request('customer_id');
            $customer = Customer::find($customerId);
            if ($customer) {
                $data['services'] = Service::with('subscription')->where('customer_id', $customerId)->get()
                    ->filter(fn (Service $service) => $this->canStartSubscription($service))->pluck('name', 'id')->toArray();
                $data['paymentMethods'] = $customer->getPaymentMethodsArray();
            } else {
                $data['step'] = 1;
            }
        }

        return $data;
    }

    public function create(Request $request)
    {
        $this->checkSubscriptionPermissions();

        return parent::create($request);
    }

    public function store(Request $request)
    {
        $this->checkSubscriptionPermissions();
        $serviceId = $request->validate(['service_id' => ['required', 'integer']])['service_id'];
        $service = Service::with('subscription')->find($serviceId);
        if ($service === null || ! $this->canStartSubscription($service)) {
            throw ValidationException::withMessages(['service_id' => __('client.services.subscription.cannot')]);
        }
        $paymentMethods = $service->customer?->getPaymentMethodsArray(true, $service->currency)->keys()->all() ?? [];
        $validated = $request->validate(['paymentmethod' => ['required', 'string', Rule::in($paymentMethods)]]);
        $subscription = Subscription::createOrUpdateForService($service, $validated['paymentmethod']);
        event(new ResourceCreatedEvent($subscription));

        return redirect()->route($this->routePath.'.index')->with('success', __($this->flashs['created']));
    }

    public function show(Subscription $subscription)
    {
        $this->checkPermission('show');
        abort_if($subscription->service === null, 404);

        return redirect()->to(route('admin.services.show', ['service' => $subscription->service]).'#renewals');
    }

    public function destroy(Subscription $subscription)
    {
        $this->checkPermission('delete');
        // The renewal reads deleted subscriptions too, and the revenue statistics read the payment logs.
        if ($subscription->isActive()) {
            $subscription->cancel();
        }
        $subscription->delete();

        return $this->deleteRedirect($subscription);
    }

    // Same permissions as enabling the automatic renewal from the service page.
    private function checkSubscriptionPermissions(): void
    {
        $this->checkPermission('create');
        staff_aborts_permission(Permission::MANAGE_SERVICES);
        staff_aborts_permission(Permission::SHOW_PAYMENT_METHODS);
    }

    private function canStartSubscription(Service $service): bool
    {
        return $service->status === Service::STATUS_ACTIVE
            && $service->cancelled_at === null
            && $service->canSubscribe()
            && ! ($service->subscription?->isActive() && $service->subscription->cancelled_at === null);
    }
}
