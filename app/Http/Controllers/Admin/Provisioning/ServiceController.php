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

namespace App\Http\Controllers\Admin\Provisioning;

use App\DTO\Admin\MassActionDTO;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\DTO\Store\ConfigOptionDTO;
use App\DTO\Store\ProductDataDTO;
use App\DTO\Store\UpgradeDTO;
use App\Events\Resources\ResourceCreatedEvent;
use App\Events\Resources\ResourceDeletedEvent;
use App\Exceptions\ExternalApiException;
use App\Exceptions\PaymentRefusedException;
use App\Exceptions\ProductConfigNotFoundException;
use App\Exceptions\WrongPaymentException;
use App\Http\Controllers\Admin\AbstractCrudController;
use App\Http\Requests\Provisioning\StoreServiceRequest;
use App\Http\Requests\Provisioning\UpdateServiceRequest;
use App\Http\Requests\Provisioning\UpgradeServiceRequest;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Admin\Permission;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Store\Pricing;
use App\Models\Store\Product;
use App\Rules\isValidBillingDayRule;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use App\Services\Store\RecurringService;
use App\Support\ServerMessage;
use App\Traits\Controllers\ServiceControllerTrait;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\QueryBuilder;

class ServiceController extends AbstractCrudController
{
    protected string $viewPath = 'admin.provisioning.services';

    protected string $routePath = 'admin.services';

    protected string $translatePrefix = 'provisioning.admin.services';

    protected string $model = Service::class;

    protected int $perPage = 25;

    protected string $searchField = 'id';

    protected array $filters = [
        'id',
        'customer_id',
        'name',
        'product_id',
    ];

    protected array $sorts = [
        'id',
        'customer_id',
        'status',
        'created_at',
    ];

    protected array $relations = ['customer', 'product'];

    use ServiceControllerTrait;

    /** @var list<string> */
    private array $deletionWarnings = [];

    public function getIndexFilters()
    {
        return collect(Service::FILTERS)->mapWithKeys(function ($k, $v) {
            return [$k => __('global.states.'.$v)];
        })->toArray();
    }

    protected function getMassActions()
    {
        return [
            new MassActionDTO('suspend', __('provisioning.admin.services.suspend.btn'), function (Service $service, ?string $reason = null) {
                return $service->suspend(filled($reason) ? $reason : Service::SUSPEND_REASON_UNSPECIFIED);
            }, __('provisioning.admin.services.suspend.reason')),
            new MassActionDTO('unsuspend', __('provisioning.admin.services.unsuspend.btn'), function (Service $service) {
                return $service->unsuspend();
            }),
            new MassActionDTO('expire', __('provisioning.admin.services.terminate.btn'), function (Service $service) {
                return $service->expire();
            }),
            new MassActionDTO('cancel', __('provisioning.admin.services.cancel.btn'), function (Service $service, ?string $reason = null) {
                return $service->cancel($reason ?? 'Not specified', now(), true);
            }, __('client.services.cancel.reason')),
            new MassActionDTO('add_days', __('provisioning.admin.services.add_days'), function (Service $service, ?string $days = null) {
                return $service->addDays($this->numberOfDays($days));
            }, __('provisioning.admin.services.add_days_question')),

            new MassActionDTO('sub_days', __('provisioning.admin.services.sub_days'), function (Service $service, ?string $days = null) {
                return $service->subDays($this->numberOfDays($days));
            }, __('provisioning.admin.services.sub_days_question')),
            new MassActionDTO('deliver', __('provisioning.admin.services.delivery.btn'), function (Service $service) {
                if (! $service->isPending()) {
                    return new ServiceStateChangeDTO($service, false, __('provisioning.admin.services.delivery.not_pending'));
                }

                return $service->deliver();
            }),
            new MassActionDTO('disable_suspension', __('provisioning.admin.services.automation.disable_suspension'), function (Service $service) {
                return $service->attachMetadata('disable_suspension', true);
            }),
            new MassActionDTO('enable_suspension', __('provisioning.admin.services.automation.enable_suspension'), function (Service $service) {
                return $service->detachMetadata('disable_suspension');
            }),
            new MassActionDTO('disable_expiration', __('provisioning.admin.services.automation.disable_expiration'), function (Service $service) {
                return $service->attachMetadata('disable_expiration', true);
            }),
            new MassActionDTO('enable_expiration', __('provisioning.admin.services.automation.enable_expiration'), function (Service $service) {
                return $service->detachMetadata('disable_expiration');
            }),
            new MassActionDTO('delete', __('global.delete'), function (Service $service) {
                $result = $this->terminateAndDelete($service);
                if ($service->trashed()) {
                    event(new ResourceDeletedEvent($service));
                }

                return $result;
            }),

        ];
    }

    private function numberOfDays(?string $days): int
    {
        $number = filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($number === false, 422, __('provisioning.admin.services.invalid_days'));

        return $number;
    }

    protected function getSearchFields()
    {
        return [
            'customer.email' => __('global.customer'),
            'id' => 'Identifier',
            'uuid' => 'UUID',
            'name' => __('global.name'),
            'product_id' => __('global.product'),
            'server_error' => [
                'label' => __('provisioning.admin.services.server_errors.filter'),
                'type' => 'select',
                'options' => [1 => __('provisioning.admin.services.server_errors.option')],
                'scope' => 'withServerError',
            ],
        ];
    }

    public function show(Service $service)
    {
        $this->checkPermission('show', $service);
        $params['item'] = $service;
        $params['panel_html'] = ProvisioningTabDTO::renderPanel($service, true);
        $params['renewals'] = $service->serviceRenewals()->whereRaw('(renewed_at IS NOT NULL OR first_period = 1)')->orderBy('created_at', 'desc')->get();
        $params['products'] = $this->getProductsList();
        $params['invoices'] = $service->customer ? $service->customer->getPendingInvoices()->mapWithKeys(function (Invoice $invoice) {
            return [$invoice->id => __('global.invoice').' - '.$invoice->invoice_number];
        })->put('none', __('global.none')) : collect()->put('none', __('global.none'));
        $params['servers'] = $this->getServersList($service->type);
        $params['types'] = $this->getProductTypes();
        $params['paymentmethods'] = $service->customer ? $service->customer->getPaymentMethodsArray(currency: $service->currency) : collect();
        $params['pricing'] = $service->getPricing();
        $params['recurrings'] = app(RecurringService::class)->getRecurrings();
        $params['upgrade_products'] = $this->upgradeChoices($service);
        if ($service->delivery_errors != null && ($service->status == Service::STATUS_PENDING || $service->hasMetadata(Service::UNSUSPENSION_DUE))) {
            // Remote error text is escaped when rendered by the admin alerts (AlertSanitizer): not escaped twice here.
            \Session::flash('warning', $service->delivery_errors);
        }
        if ($service->hasMetadata('renewal_error')) {
            \Session::flash('error', sprintf('Renewal error (trial : %d) : %s', $service->getMetadata('renewal_tries'), $service->getMetadata('renewal_error')));
        }
        if ($service->isExpired()) {
            \Session::flash('warning', __('provisioning.admin.services.expired'));
        }
        if ($service->trial_ends_at != null && $service->trial_ends_at->isFuture()) {
            \Session::flash('info', __('client.alerts.service_trial_ends_at', ['date' => $service->trial_ends_at->format('d/m')]));
        }
        if ($service->isCancelled() || $service->cancelled_at != null) {
            if ($service->cancelled_at->isPast()) {
                \Session::flash('warning', __('client.alerts.service_cancelled'));
            } else {
                \Session::flash('info', __('client.alerts.service_cancelled_and_not_expired'));
            }
        }

        return $this->showView($params);
    }

    public function subscription(Request $request, Service $service)
    {
        abort_if(! staff_has_permission('admin.show_payment_methods'), 403);
        $this->checkPermission('update', $service);
        if (! $service->canSubscribe()) {
            return back()->with('error', __('client.services.subscription.cannot'));
        }
        if (array_key_exists('cancel', $request->all())) {
            $service->subscription->cancel();

            return back()->with('success', __('client.services.subscription.cancelled', ['date' => $service->expires_at->format('d/m')]));
        }
        $paymentmethods = $service->customer->getPaymentMethodsArray(true, $service->currency)->keys()->join(',');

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

        return redirect()->route($this->routePath.'.show', [$service])->with('success', __('client.services.subscription.success', ['date' => $subscription->getNextPaymentDate()]));
    }

    public function massAction(Request $request)
    {
        // Mass delivery provisions services like the delivery route, which has its own permission.
        if ($request->get('action') === 'deliver') {
            staff_aborts_permission('admin.deliver_services');
        }

        return parent::massAction($request);
    }

    public function upgrade(UpgradeServiceRequest $request, Service $service)
    {
        $this->checkPermission('update', $service);
        $validated = $request->validated();
        abort_if($service->product === null, 404);
        $product = Product::find($validated['product_id']);
        if (! $service->upgradeProducts()->contains('id', $product->id)) {
            return redirect()->route('admin.services.show', ['service' => $service])->with('error', __('client.alerts.service_upgrade_not_allowed'));
        }
        try {
            $upgrade = ServiceService::upgradeService($service, $product, $validated['type']);
            if ($upgrade instanceof Invoice) {
                return redirect()->route('admin.invoices.show', ['invoice' => $upgrade->id]);
            } else {
                return redirect()->route('admin.services.show', ['service' => $service])->with('success', __($this->translatePrefix.'.upgrade.success'));
            }
        } catch (PaymentRefusedException $e) {
            return redirect()->route('admin.services.show', ['service' => $service])->with('error', $e->customerMessage());
        } catch (ExternalApiException $e) {
            report($e);

            return redirect()->route('admin.services.show', ['service' => $service])->with('error', __($this->translatePrefix.'.upgrade.failed', ['error' => ServerMessage::of($e)]));
        }
    }

    public function create(Request $request)
    {
        $this->checkPermission('create');
        if ($request->query->has('customer_id') && $request->query->has('type') && $request->query->has('product_id')) {
            $types = app('extension')->getProductTypes()->keys()->merge(['none'])->toArray();
            $data = $request->only('customer_id', 'type', 'product_id');
            $data['product_id'] = ($data['product_id'] ?? 'none') == 'none' ? null : $data['product_id'];
            $validator = \Validator::make($data, [
                'customer_id' => ['nullable', 'required', 'integer', Rule::exists('customers', 'id')],
                'type' => ['nullable', 'required', 'string', 'max:255', Rule::in($types)],
                'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')],
            ]);
            if ($validator->fails()) {
                return back()->with('error', __('provisioning.admin.services.invalid_customer'));
            }
            $product = null;
            if ($data['product_id'] != null) {
                $product = Product::find($data['product_id']);
                if ($product->type != $data['type'] ?? 'none') {
                    return back()->with('error', __('provisioning.admin.services.invalid_product_type', ['product' => $product->type, 'type' => $data['type']]));
                }
                $price = $product->getFirstPrice();
                $data['name'] = $product->name;
                $data['currency'] = $price->currency;
                $data['billing'] = $price->recurring;
                $data['expires_at'] = app(RecurringService::class)->addFromNow($price->recurring);
            } else {
                $data['currency'] = currency();
                $data['billing'] = 'monthly';
                $data['expires_at'] = now()->addMonth();
            }
            $params['step'] = 2;
            $typed = $request->old() ?? [];
            $params['item'] = new Service(array_filter(Arr::only($typed, ['currency', 'billing', 'max_renewals']), 'is_string') + $data);
            $params['servers'] = $this->getServersList($data['type'] ?? 'none');
            $server = null;
            if ($product !== null) {
                $productServer = $product->productType()->server();
                if ($productServer !== null) {
                    try {
                        $server = $productServer->findServer($product);
                    } catch (ProductConfigNotFoundException $e) {
                        // A missing product configuration is actionable by the admin, unlike an internal failure.
                        return back()->with('error', $e->getMessage());
                    } catch (\Exception $e) {
                        return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
                    }
                }
                if ($server === null) {
                    $server = Server::getAvailable()->where('type', $data['type'])->first();
                }
            }
            if ($server != null) {
                $params['item']->fill(['server_id' => $server->id]);
            }
            $server = $params['item']->productType()->server();
            $params['importHTML'] = ($server != null && $server->importService() && staff_has_permission('admin.deliver_services')) ? $server->importService()->render($params['item'], $data) : null;
            $params['dataHTML'] = ($server != null && $params['item']->productType()->data($product ?? null) != null) ? $params['item']->productType()->data($product ?? null)->renderAdmin(new ProductDataDTO($params['item']->product ?? (new Product(['id' => -1])), $request->all() + ['in_admin' => true, 'service_creation' => true], [], [])) : null;
            $params['recurrings'] = app(RecurringService::class)->getRecurrings();
            $params['pricing'] = $params['item']->getPricing();
            $params['options'] = $product ? $product->configoptions()->orderBy('sort_order')->get() : collect();
            $params['options_html'] = $params['options']->map(fn (ConfigOption $option) => (new ConfigOptionDTO($option, Arr::get($typed, 'options.'.$option->key, $option->default_value)))->render())->implode('');
            $params['options_prices'] = $params['options']->flatMap(fn (ConfigOption $option) => $option->getPriceLines($params['item']->customer, $product->serviceNature()));
            $params['customer_id'] = $request->get('customer_id');
            $params['item']->customer_id = $request->get('customer_id');
        } else {
            $params['item'] = (new Service([]));
            $params['products'] = $this->getProductsList();
            $params['types'] = $this->getProductTypes();
            $params['product_id'] = current($params['products']->keys());
            $params['step'] = 1;
            $params['dataHTML'] = null;
            $params['productTypes'] = Product::getAvailable(true)->pluck('type', 'id');
            $params['defaultCustomer'] = request()->query('customer_id');
            $params['item']->customer_id = $request->get('customer_id');
        }

        return $this->createView($params);
    }

    public function store(StoreServiceRequest $request)
    {
        $this->checkPermission('create');
        // Importing marks an existing account as active: a delivery decision, checked before anything is created.
        $import = array_key_exists('import', $request->all());
        if ($import) {
            staff_aborts_permission('admin.deliver_services');
        }
        $fields = $this->validatedTypeFields($request, $import);
        if ($import) {
            return $this->import($request, $fields);
        }
        $service = $this->createFromForm($request);
        if (array_key_exists('create', $request->all())) {
            return $this->createNew($request, $service, $fields);
        }
    }

    private function createFromForm(StoreServiceRequest $request): Service
    {
        $service = Service::create($request->validated());
        $service->saveOptions($request->get('options', []) ?? []);

        return $service;
    }

    /** The fields added to the form by the type of the service, checked before anything is created. Null when it adds none. */
    private function validatedTypeFields(StoreServiceRequest $request, bool $import): ?array
    {
        $service = new Service($request->validated());
        $form = $import ? $service->productType()->server()?->importService() : $service->productType()->data($service->product);
        if ($form === null) {
            return null;
        }
        $validator = \Validator::make($request->all(), $form->validate());
        if ($validator->fails()) {
            $this->refuseForm($validator->errors()->messages());
        }

        return $validator->validated();
    }

    /** @param  array<string, list<string>>  $messages  shown above the form, which keeps what was typed */
    private function refuseForm(array $messages): never
    {
        \Session::flash('error', implode('<br>', Arr::flatten($messages)));

        throw ValidationException::withMessages($messages);
    }

    public function tab(Service $service, string $tab)
    {
        $this->checkPermission('show', $service);
        $panel = $service->productType()->panel();
        if ($panel == null) {
            return redirect()->route('admin.services.show', ['service' => $service]);
        }
        $current_tab = $panel->getTab($service, $tab);
        if (! $current_tab) {
            return redirect()->route('admin.services.show', ['service' => $service])->with('error', __('provisioning.admin.services.tab_not_found'));
        }
        $tab_html = $current_tab->renderTab($service, true);
        if ($tab_html instanceof \Illuminate\Http\Response || $tab_html instanceof \Illuminate\Http\RedirectResponse) {
            return $tab_html;
        }
        $params['item'] = $service;
        $params['panel_html'] = $tab_html;
        $params['renewals'] = $service->serviceRenewals()->whereRaw('(renewed_at IS NOT NULL OR first_period = 1)')->orderBy('created_at', 'desc')->get();
        $params['paymentmethods'] = $service->customer->getPaymentMethodsArray(currency: $service->currency);
        $params['invoices'] = $service->customer->getPendingInvoices()->mapWithKeys(function (Invoice $invoice) {
            return [$invoice->id => __('global.invoice').' - '.$invoice->invoice_number];
        })->put('none', __('global.none'));
        $params['intab'] = true;

        $params['upgrade_products'] = $this->upgradeChoices($service);

        return $this->showView($params);
    }

    private function upgradeChoices(Service $service): Collection
    {
        return $service->upgradeProducts()->mapWithKeys(fn (Product $product) => [
            $product->id => $product->trans('name').' - '.(new UpgradeDTO($service))->generatePrice($product)->pricingMessage(),
        ]);
    }

    public function updateData(Request $request, Service $service)
    {
        $this->checkPermission('update', $service);
        $validated = $request->validate([
            'data' => 'required|json|max:65535',
        ]);
        $data = json_decode($validated['data'], true);
        if (is_array($data) && is_array($service->data)) {
            // The form never shows the stored credentials: keep them unless new values are typed in.
            $data += Service::onlySecrets($service->data);
        }
        $service->data = $data;
        $service->save();

        return $this->updateRedirect($service);
    }

    public function renew(Request $request, Service $service)
    {
        $this->checkPermission(Permission::CREATE_INVOICES, $service);
        if ($service->invoice_id != null) {
            try {
                ServiceService::refuseWhileBeingPaid($service, withUpgrades: false);
            } catch (PaymentRefusedException $e) {
                return back()->with('error', $e->customerMessage());
            }
            $service->invoice?->withdrawService($service);
            $service->invoice_id = null;
            $service->save();

            return back()->with('success', __('provisioning.admin.services.renewals.removed'));
        } else {
            try {
                $mode = $request->invoice_id == 'none' ? InvoiceService::CREATE_INVOICE : InvoiceService::APPEND_SERVICE;
                $invoice_id = $request->get('invoice_id') == 'none' ? null : $request->get('invoice_id');
                $invoice = ServiceService::createRenewalInvoice($service, $request->get('billing'), $mode, $invoice_id);
                $service->invoice_id = $invoice->id;
                $service->save();
            } catch (WrongPaymentException $e) {
                // The reason is a business rule that the staff member can act on.
                return back()->with('error', $e->getMessage());
            } catch (\Exception $e) {
                return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
            }
        }

        return redirect()->route('admin.invoices.show', ['invoice' => $invoice->id]);
    }

    public function retryServerRenewal(Service $service): \Illuminate\Http\RedirectResponse
    {
        staff_aborts_permission('admin.deliver_services');
        if (! $service->canRetryServerRenewal()) {
            return back()->with('error', __('provisioning.admin.services.renewals.refused.none'));
        }
        $result = $service->retryServerRenewal();
        ActionLog::log(ActionLog::OTHER, Service::class, $service->id, auth('admin')->id(), null, ['message' => 'service:retry-renewal']);

        return $result->success
            ? back()->with('success', __('provisioning.admin.services.renewals.refused.retried'))
            : back()->with('error', __('provisioning.admin.services.renewals.refused.failed', ['error' => $result->message]));
    }

    public function changeStatus(Request $request, Service $service, string $status)
    {
        $this->checkPermission('update', $service);
        $automationActions = [
            'disable_suspension' => ['disable_suspension', true],
            'enable_suspension' => ['disable_suspension', false],
            'disable_expiration' => ['disable_expiration', true],
            'enable_expiration' => ['disable_expiration', false],
        ];
        if (isset($automationActions[$status])) {
            [$metadata, $enabled] = $automationActions[$status];
            $enabled ? $service->attachMetadata($metadata, true) : $service->detachMetadata($metadata);

            return back()->with('success', __('provisioning.admin.services.automation.'.$status.'_success'));
        }
        if (! in_array($status, ['suspend', 'unsuspend', 'expire', 'cancel', 'cancel_delivery'])) {
            return back()->with('error', __('provisioning.admin.services.invalid_status'));
        }
        if ($status == 'suspend') {
            $request->validate([
                'reason' => 'nullable|string|max:255',
            ]);
        }
        [$result, $status] = ServiceService::changeServiceStatus($request, $service, $status);
        if ($result->success) {
            if (isset($result->data['paid_invoice'])) {
                \Session::flash('warning', __('provisioning.admin.services.cancel.paid_invoice', ['number' => $result->data['paid_invoice']]));
            }

            return back()->with('success', __('provisioning.admin.services.'.$status.'.success'));
        } else {
            return back()->with('error', __('provisioning.admin.services.status_change_failed', ['error' => $result->message]));
        }
    }

    public function update(UpdateServiceRequest $request, Service $service)
    {
        $this->checkPermission('update', $service);
        try {
            $service->fill($request->validated());
            $service->recordSuspensionOfChosenStatus();
            $service->save();
        } catch (\Exception $e) {
            return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
        }
        if ($request->validated('resync') && $service->product_id != null) {
            Pricing::where('related_id', $service->id)->where('related_type', 'service')->delete();
            PricingService::forgot();

            return $this->updateRedirect($service);
        }
        if ($service->product_id != null) {
            Pricing::createOrUpdateIfChanged($request->validated(), $service->product_id, 'product', $service->id, 'service', $service->currency);
        } else {
            Pricing::createOrUpdateFromArray($request->validated(), $service->id, 'service');
        }
        PricingService::forgot();

        return $this->updateRedirect($service);
    }

    public function delivery(Service $service)
    {
        staff_aborts_permission('admin.deliver_services');
        if ($service->isPending()) {
            try {
                $result = $service->deliver();
                if ($result->success) {
                    return back()->with('success', __('provisioning.admin.services.delivery.success'));
                } else {
                    return back()->with('error', $result->message);
                }
            } catch (\Throwable $e) {
                return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
            }
        }

        return back()->with('error', __('provisioning.admin.services.delivery.not_pending'));
    }

    public function reinstall(Service $service): \Illuminate\Http\RedirectResponse
    {
        staff_aborts_permission('admin.deliver_services');
        if ($service->isPending()) {
            try {
                // Only removes what the failed delivery left on the server: the end date, the stock and the subscription stay as they are.
                $result = $service->productType()->server()?->expireAccount($service);
                $redirect = back()->with('info', __('provisioning.admin.services.delivery.reinstall'));

                return $result === null || $result->success ? $redirect : $redirect->with('error', $result->message);
            } catch (\Exception $e) {
                return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
            }
        }

        return back()->with('error', __('provisioning.admin.services.delivery.not_pending'));
    }

    public function search(Request $request)
    {
        $q = $request->get('q');
        if (filter_var($q, FILTER_VALIDATE_EMAIL)) {
            $customer = Customer::select('id')->where('email', $q)->first();
            if ($customer == null) {
                return $this->model::where('id', -1)->paginate($this->perPage);
            }

            return $this->model::where('customer_id', $customer->id)->paginate($this->perPage);
        }

        return $this->model::where('id', $q)->paginate($this->perPage);
    }

    public function destroy(Service $service, Request $request)
    {
        $this->checkPermission('delete', $service);
        $request->validate(['cancel_invoice_item_delivery' => ['sometimes', 'boolean']]);

        $result = $this->terminateAndDelete($service);
        if (! $result->success) {
            return back()->with('error', $result->message);
        }

        if ($request->boolean('cancel_invoice_item_delivery')) {
            foreach ($service->pendingInvoiceItems()->get() as $invoiceItem) {
                $invoiceItem->cancel();
            }
        }

        return $this->deleteRedirect($service);
    }

    private function terminateAndDelete(Service $service): ServiceStateChangeDTO
    {
        $result = ServiceService::terminateAndDelete($service);
        if ($result->success || ! $service->trashed()) {
            return $result;
        }
        $this->deletionWarnings[] = '#'.$service->id.' : '.__('provisioning.admin.services.delete_failed', ['error' => $result->message]);
        \Session::flash('warning', implode('<br>', $this->deletionWarnings));

        return new ServiceStateChangeDTO($service, true, $result->message);
    }

    private function import(StoreServiceRequest $request, ?array $fields): \Illuminate\Http\RedirectResponse
    {
        try {
            // An import that the server refuses leaves nothing behind, so it can be tried again.
            $service = DB::transaction(function () use ($request, $fields) {
                $service = $this->createFromForm($request);
                if ($fields === null) {
                    return $service;
                }
                $result = $service->productType()->server()->importService()->import($service, $fields + $request->validated());
                if (! $result->success) {
                    throw new ExternalApiException($result->message);
                }
                $service->delivery_errors = null;
                $service->status = Service::STATUS_ACTIVE;
                $service->save();
                if ($service->product_id != null) {
                    Pricing::createOrUpdateIfChanged($request->validated(), $service->product_id, 'product', $service->id, 'service', $service->currency);
                } else {
                    Pricing::createOrUpdateFromArray($request->validated(), $service->id, 'service');
                }

                return $service;
            });
        } catch (ExternalApiException $e) {
            $this->refuseForm(['import' => [ServerMessage::of($e)]]);
        }
        PricingService::forgot();

        return redirect()->route('admin.services.show', ['service' => $service])->with('success', __('provisioning.admin.services.imported'));
    }

    private function createNew(StoreServiceRequest $request, Service $service, ?array $fields)
    {
        $this->checkPermission('create');
        // Provisioning has its own permission, like the delivery route: without it the service stays pending.
        $canDeliver = staff_has_permission('admin.deliver_services');
        $service->attachMetadata('service_created_by', auth('admin')->id());
        $service->attachMetadata('service_created_at', now());
        if ($canDeliver) {
            $service->attachMetadata('must_created_manually', '1');
        }
        $service->save();
        if ($service->product_id != null) {
            Pricing::createOrUpdateIfChanged($request->validated(), $service->product_id, 'product', $service->id, 'service', $service->currency);
        } else {
            Pricing::createOrUpdateFromArray($request->validated(), $service->id, 'service');
        }
        PricingService::forgot();
        if ($fields !== null) {
            $service->data = $service->productType()->data($service->product ?? null)->parameters(new ProductDataDTO($service->product ?? (new Product(['id' => -1])), $request->all() + ['in_admin' => true, 'service_creation' => true], $fields));
            $service->save();

            /** @var ServiceStateChangeDTO $result */
            try {
                $result = $canDeliver ? $service->deliver() : null;
                $failure = $result?->success === false ? $result->message : null;
                if ($result?->success) {
                    $service->delivery_errors = null;
                    $service->status = Service::STATUS_ACTIVE;
                    $service->save();
                }
            } catch (\Throwable $e) {
                // deliver() already keeps the refusal of a server: only an internal failure comes here.
                $failure = report_failure($e) ?? __('global.unexpected_error');
                $service->delivery_errors = $failure;
                $service->status = Service::STATUS_PENDING;
                $service->save();
            }
            if ($failure !== null) {
                event(new ResourceCreatedEvent($service));

                return redirect()->route($this->routePath.'.show', [$service->id])->with('error', __('provisioning.admin.services.create.not_delivered', ['error' => $failure]));
            }
        }

        return $this->storeRedirect($service)->with('success', __($canDeliver ? 'provisioning.admin.services.create.created' : 'provisioning.admin.services.create.created_pending'));
    }

    protected function queryIndex(): LengthAwarePaginator
    {
        return QueryBuilder::for($this->model)
            ->allowedFilters(array_merge($this->getAllowedSearchFilters(), [$this->filterField, 'status']))
            ->allowedSorts($this->sorts)
            ->with($this->relations)
            ->when(! request()->has('filter.status'), function ($query) {
                $query->where('status', '!=', 'hidden');
            })
            ->orderBy('created_at', 'desc')
            ->paginate($this->perPage)
            ->appends(request()->query());
    }
}
