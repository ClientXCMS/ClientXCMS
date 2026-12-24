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

namespace App\Http\Controllers\Front\Provisioning;

use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Exceptions\PaymentRefusedException;
use App\Exceptions\WrongPaymentException;
use App\Http\Controllers\Controller;
use App\Models\Billing\Gateway;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Models\Store\Group;
use App\Models\Store\Product;
use App\Rules\isValidBillingDayRule;
use App\Services\Account\AccountEditService;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\RecurringService;
use App\Traits\Controllers\ServiceControllerTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceController extends Controller
{
    use ServiceControllerTrait;

    public function index(Request $request)
    {
        $user = auth('web')->user();
        $filter = $request->get('filter');

        if ($filter) {
            if (! in_array($filter, array_keys($this->getFilters()))) {
                return redirect()->route('front.services.index');
            }
            if (in_array($filter, Service::FILTERS)) {
                $services = Service::accessibleBy($user)
                    ->when($filter !== 'all', function ($query) use ($filter) {
                        $query->where('status', $filter);
                    })
                    ->orderBy('created_at', 'desc')
                    ->paginate(10);
            } else {
                $group = Group::where('slug', $filter)->first();
                if (! $group) {
                    return redirect()->route('front.services.index');
                }
                $products = $group->products->pluck('id');
                if ($group->isGroup()) {
                    foreach ($group->groups as $subgroup) {
                        $products = $products->merge($subgroup->products->pluck('id'));
                    }
                }
                $services = Service::accessibleBy($user)
                    ->whereIn('product_id', $products)
                    ->where('status', '!=', 'hidden')
                    ->orderBy('created_at', 'desc')
                    ->paginate(10);
            }
        } else {
            $filter = null;
            $services = Service::accessibleBy($user)
                ->where('status', '!=', 'hidden')
                ->orderBy('created_at', 'desc')
                ->paginate(10);
        }

        return view('front.provisioning.services.index', [
            'services' => $services,
            'filter' => $filter,
            'filters' => $this->getFilters(),
            'gateways' => GatewayService::getAvailable(),
        ]);
    }

    public function upgrade(Service $service)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.upgrade')) {
            abort(404);
        }
        abort_if($service->status !== Service::STATUS_ACTIVE, 404);
        abort_if(! $service->canUpgrade(), 404);
        $customer = $service->customer;
        $gateways = GatewayService::getAvailableFor($service->currency);
        $products = $service->product->getUpgradeProducts();

        return view('front.provisioning.services.upgrade', compact('service', 'customer', 'gateways', 'products'));
    }

    public function options(Service $service)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.options')) {
            abort(404);
        }
        abort_if($service->state == 'pending', 404);
        $customer = $service->customer;
        $gateways = GatewayService::getAvailableFor($service->currency);

        return view('front.provisioning.services.options', compact('service', 'customer', 'gateways'));
    }

    public function upgradeProcess(Service $service, Product $product)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.upgrade')) {
            abort(404);
        }
        abort_if($service->status !== Service::STATUS_ACTIVE, 404);
        abort_if(! $service->canUpgrade(), 404);
        abort_if(! $product->isValid(), 404);
        if (! in_array($product->id, $service->product->getUpgradeProducts()->pluck('id')->toArray())) {
            return redirect()->route('front.services.upgrade', ['service' => $service->uuid])->with('error', __('client.alerts.service_upgrade_not_allowed'));
        }
        try {
            $invoice = InvoiceService::createInvoiceFromUpgrade($service, $product);
        } catch (PaymentRefusedException $e) {
            return redirect()->route('front.services.upgrade', ['service' => $service->uuid])->with('error', $e->customerMessage());
        } catch (\Exception $e) {
            report_failure($e);

            return redirect()->route('front.services.upgrade', ['service' => $service->uuid])->with('error', __('client.alerts.power_error'));
        }

        return redirect()->route('front.invoices.show', ['invoice' => $invoice->id]);
    }

    public function show(Service $service)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.show')) {
            abort(404);
        }
        abort_if($service->state == 'pending', 404);
        $customer = $service->customer;
        $gateways = GatewayService::getAvailableFor($service->currency);
        $panel_html = ProvisioningTabDTO::renderPanel($service);
        if ($service->hasMetadata('renewal_error')) {
            \Session::flash('error', __('client.services.subscription.failed', ['date' => $service->getMetadata('renewal_last_try'), 'tries' => $service->getMetadata('renewal_tries')]));
        }
        if ($service->invoice_id != null && $service->canRenew() && $service->getSubscription()->isActive()) {
            \Session::flash('warning', __('client.alerts.service_not_paid', ['url' => route('front.invoices.show', ['invoice' => $service->invoice])]));
        }
        if ($service->isCancelled() || $service->cancelled_at != null) {
            if ($service->cancelled_at->isPast()) {
                \Session::flash('warning', __('client.alerts.service_cancelled'));
            } else {
                \Session::flash('info', __('client.alerts.service_cancelled_and_not_expired'));
            }
        }
        if ($service->trial_ends_at != null && $service->trial_ends_at->isFuture()) {
            \Session::flash('info', __('client.alerts.service_trial_ends_at', ['date' => $service->trial_ends_at->format('d/m')]));
        }
        $subUserAccesses = collect();
        $serviceSubUserPermissions = [];
        if ($service->customer_id === auth('web')->id()) {
            $subUserAccesses = auth('web')->user()->ownedAccountAccesses()->with(['subCustomer', 'services'])->orderBy('created_at', 'desc')->get();
            $serviceSubUserPermissions = \App\Models\Account\CustomerAccountAccess::SERVICE_PERMISSIONS;
        }

        return view('front.provisioning.services.show', compact('service', 'customer', 'gateways', 'panel_html', 'subUserAccesses', 'serviceSubUserPermissions'));
    }

    public function status(Request $request, Service $service): JsonResponse
    {
        $user = $request->user('web');
        if ($user === null || ! $user->hasServicePermission($service, 'service.show')) {
            abort(404);
        }

        $data = [
            'status_badge_html' => view('components.badge-state-componant', [
                'state' => $service->status,
            ])->render(),
        ];

        if ($request->boolean('panel')) {
            $tabUuid = $request->query('tab');

            if (is_string($tabUuid) && $tabUuid !== '') {
                $panel = $service->productType()->panel();
                $currentTab = $panel?->getTab($service, $tabUuid);

                if ($currentTab === null) {
                    abort(404);
                }

                $data['panel_html'] = (string) $currentTab->renderTab($service);
            } else {
                $data['panel_html'] = (string) ProvisioningTabDTO::renderPanel($service);
            }
        }

        return response()->json($data);
    }

    public function renew(Request $request, Service $service, string $gateway)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.renew')) {
            abort(404);
        }
        if (! $service->canRenew()) {
            return redirect()->route('front.services.show', ['service' => $service])->with('error', __('client.alerts.cannot_renew'));
        }
        $gateway = \App\Models\Billing\Gateway::getAvailable()->where('uuid', $gateway)->first();
        abort_if(! $gateway, 404);
        try {
            $invoice = ServiceService::createRenewalInvoice($service, $service->billing);

            return $invoice->pay($gateway, $request);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());
            $message = $e->customerMessage();
            if (auth('admin')->check()) {
                $message .= ' Debug admin : '.$e->getMessage();
            }

            return back()->with('error', $message);
        }
    }

    public function tab(Service $service, string $tab)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.show')) {
            abort(404);
        }
        $customer = $service->customer;
        $gateways = GatewayService::getAvailable();
        $panel = $service->productType()->panel();
        if ($panel == null) {
            return redirect()->route('front.services.show', ['service' => $service->uuid]);
        }
        $current_tab = $panel->getTab($service, $tab);

        if (! $current_tab) {
            return redirect()->route('admin.services.show', ['service' => $service])->with('error', __('provisioning.admin.services.tab_not_found'));
        }
        $panel_html = $current_tab->renderTab($service);
        if ($panel_html instanceof \Illuminate\Http\Response || $panel_html instanceof \Illuminate\Http\RedirectResponse) {
            return $panel_html;
        }

        return view('front.provisioning.services.show', compact('current_tab', 'panel_html', 'service', 'customer', 'gateways'));
    }

    public function renewal(Service $service)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.renewal')) {
            abort(404);
        }
        $customer = $service->customer;
        $gateways = GatewayService::getAvailableFor($service->currency);
        $renewals = $service->serviceRenewals()->whereNotNull('renewed_at')->orderBy('created_at', 'desc')->paginate(10);

        return view('front.provisioning.services.renewal', compact('gateways', 'service', 'customer', 'renewals'));
    }

    public function billing(Request $request, Service $service)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.billing')) {
            abort(404);
        }
        // Only switching between recurring cycles is allowed from the client area: moving to (or from) a
        // one-time or free cycle would wipe the expiry date without the one-time price ever being paid.
        $recurringService = app(RecurringService::class);
        $isRecurring = function (?string $billing) use ($recurringService): bool {
            return $billing !== null && $recurringService->has($billing) && ($recurringService->get($billing)['months'] ?? 0) > 0;
        };
        if (! $isRecurring($service->billing) || $service->expires_at == null) {
            abort(403);
        }
        $recurrings = collect($service->pricingAvailable($service->currency))->map(function ($recurring) {
            return $recurring->recurring;
        })->filter($isRecurring)->join(',');
        $gateways = Gateway::getAvailable();
        // Paying from here creates and pays a renewal: it is subject to the same rules as the renew action
        // (status, grace window, max renewals), otherwise an expired or cancelled service could be revived.
        if ($request->has('pay') && ! $service->canRenew()) {
            return redirect()->route('front.services.show', ['service' => $service->uuid])->with('error', __('client.alerts.cannot_renew'));
        }
        $this->validate($request, [
            'billing' => 'required|in:'.$recurrings,
            'gateway' => 'nullable|in:'.$gateways->pluck('uuid')->join(','),
        ]);
        if ($service->billing !== $request->get('billing')) {
            try {
                ServiceService::refuseWhileBeingPaid($service, withUpgrades: ! $request->has('pay'));
            } catch (PaymentRefusedException $e) {
                return back()->with('error', $e->customerMessage());
            }
        }
        $service->billing = $request->get('billing');
        event(new \App\Events\Core\Service\ServiceChangeBillingEvent($service, $request->get('billing')));
        $service->save();
        if ($request->has('pay')) {
            try {
                $invoice = ServiceService::createRenewalInvoice($service, $service->billing);
                $gateway = $gateways->where('uuid', $request->get('gateway'))->first();

                return $invoice->pay($gateway, $request);
            } catch (WrongPaymentException $e) {
                logger()->error($e->getMessage());
                $message = $e->customerMessage();
                if (auth('admin')->check()) {
                    $message .= ' Debug admin : '.$e->getMessage();
                }

                return back()->with('error', $message);
            }
        }

        return redirect()->route('front.services.show', ['service' => $service->uuid])->with('success', __('client.alerts.service_billing_updated'));
    }

    public function name(Request $request, Service $service)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.name')) {
            abort(404);
        }
        $this->validate($request, [
            'name' => 'required|string|max:50|'.AccountEditService::NO_ANGLE_BRACKETS_RULE,
        ]);
        $service->name = $request->get('name');
        event(new \App\Events\Core\Service\ServiceChangeNameEvent($service, $request->get('name')));
        $service->save();

        return redirect()->route('front.services.show', ['service' => $service->uuid])->with('success', __('client.alerts.service_name_updated'));
    }

    public function cancel(Request $request, Service $service)
    {

        if (! auth('web')->user()->hasServicePermission($service, 'service.cancel')) {
            abort(404);
        }
        if ($service->isOneTime()) {
            $request->request->set('expiration', 'now');
        }
        if ($service->cancelled_at != null) {
            // Only a cancellation that has not taken effect yet can be reverted.
            if (! $service->canUncancel()) {
                return redirect()->route('front.services.show', ['service' => $service->uuid])->with('error', __('client.alerts.cannot_cancel'));
            }
            $service->uncancel();

            return redirect()->route('front.services.show', ['service' => $service->uuid])->with('success', __('client.alerts.service_uncancelled'));
        }
        $request->validate([
            'reason' => ['required', 'string', 'exists:cancellation_reasons,id'],
            'details' => 'nullable|string|max:2000',
            'expiration' => ['required', 'string', 'in:end_of_period,now'],
        ]);
        if (! $service->canCancel()) {
            return redirect()->route('front.services.show', ['service' => $service->uuid])->with('error', __('client.alerts.cannot_cancel'));
        }
        $cancellationReason = \App\Models\Provisioning\CancellationReason::findOrFail($request->reason);

        if ($cancellationReason->cancellation_mode === \App\Models\Provisioning\CancellationReason::MODE_SUPPORT_TICKET) {
            return redirect()->route('front.support.create', [
                'cancellation_service' => $service->uuid,
                'cancellation_reason' => $cancellationReason->id,
                'cancellation_expiration' => $request->expiration,
                'cancellation_details' => $request->details,
            ])
                ->with('info', __('provisioning.cancellation.requires_ticket'));
        }

        if (
            $cancellationReason->cancellation_mode === \App\Models\Provisioning\CancellationReason::MODE_AFTER_EXPIRATION
            && $service->expires_at !== null
            && $service->expires_at->isFuture()
        ) {
            return redirect()->route('front.services.show', ['service' => $service->uuid])
                ->with('error', __('provisioning.cancellation.after_expiration_only'));
        }

        $reason = $cancellationReason->reason.(! empty($request->details) ? ' - '.$request->details : '');

        if ($cancellationReason->cancellation_mode === \App\Models\Provisioning\CancellationReason::MODE_IMMEDIATE) {
            $request->request->set('expiration', 'now');
        }

        $date = $request->expiration == 'end_of_period' ? $service->expires_at : new \DateTime;
        $service->cancel($reason, $date, $request->expiration == 'now');
        $service->update(['cancellation_reason_id' => $cancellationReason->id]);

        return redirect()->route('front.services.show', ['service' => $service->uuid])->with('success', __('client.alerts.service_cancelled'));
    }

    public function subscription(Request $request, Service $service)
    {
        if (! auth('web')->user()->hasServicePermission($service, 'service.subscription')) {
            abort(404);
        }
        if (! $service->canSubscribe()) {
            return back()->with('error', __('client.services.subscription.cannot'));
        }
        if (array_key_exists('cancel', $request->all())) {
            $service->subscription->cancel();

            return back()->with('success', __('client.services.subscription.cancelled', ['date' => $service->expires_at->format('d/m')]));
        }
        $paymentmethods = $service->customer->getPaymentMethodsArray(true)->keys()->join(',');
        if (empty($paymentmethods)) {
            return back()->with('error', __('client.services.subscription.cannot'));
        }
        $validated = $request->validate([
            'paymentmethod' => "in:$paymentmethods",
            'billing_day' => ['nullable', 'between:1,28', new isValidBillingDayRule($service)],
        ]);
        $paymentmethod = $validated['paymentmethod'];
        $subscription = Subscription::createOrUpdateForService($service, $paymentmethod);
        if ($request->has('billing_day')) {
            $billingDay = $request->get('billing_day');
            $subscription->setBillingDay($billingDay);

            return back()->with('success', __('client.services.subscription.billing_day_updated', ['date' => $subscription->getNextPaymentDate()]));
        }

        return back()->with('success', __('client.services.subscription.success', ['date' => $subscription->getNextPaymentDate()]));
    }

    public function getFilters()
    {
        return Service::FILTERS + Group::getAvailable()->whereNull('parent_id')->pluck('name', 'slug')->toArray();
    }
}
