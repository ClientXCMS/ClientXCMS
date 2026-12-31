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

use App\DTO\Admin\MassActionDTO;
use App\DTO\Store\ProductDataDTO;
use App\DTO\Store\ProductPriceDTO;
use App\Events\Core\Invoice\InvoiceCreated;
use App\Exceptions\WrongPaymentException;
use App\Helpers\Countries;
use App\Http\Controllers\Admin\AbstractCrudController;
use App\Http\Requests\Billing\ExportInvoiceRequest;
use App\Http\Requests\Billing\InvoiceDraftRequest;
use App\Http\Requests\Billing\StoreInvoiceRequest;
use App\Http\Requests\Billing\UpdateInvoiceRequest;
use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Store\Coupon;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\InvoiceExporterService;
use App\Services\Store\GatewayService;
use App\Services\Store\RecurringService;
use App\Services\Store\ServiceNature;
use App\Support\OrderForm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Spatie\QueryBuilder\QueryBuilder;

class InvoiceController extends AbstractCrudController
{
    protected string $viewPath = 'admin.core.invoices';

    protected string $routePath = 'admin.invoices';

    protected string $translatePrefix = 'admin.invoices';

    protected string $model = Invoice::class;

    protected int $perPage = 25;

    protected string $searchField = 'email';

    protected array $relations = ['customer', 'gateway'];

    public function getIndexFilters()
    {
        return collect(Invoice::FILTERS)->merge([Invoice::STATUS_DRAFT => Invoice::STATUS_DRAFT])->mapWithKeys(function ($k, $v) {
            return [$k => __('global.states.'.$v)];
        })->toArray();
    }

    public function getSearchFields()
    {
        return [
            'id' => 'ID',
            'customer.email' => __('global.customer'),
            'invoice_number' => __('admin.invoices.invoice_number'),
            'external_id' => __('admin.invoices.show.external_id'),
            'uuid' => 'UUID',
            'status_filter' => [
                'label' => __('global.status'),
                'type' => 'select',
                'fields' => [$this->filterField],
                'options' => $this->getIndexFilters(),
            ],
        ];
    }

    protected function getDateRangeSearchFields(): array
    {
        return [
            'created_at_range' => [
                'label' => __('admin.invoices.filters.created_range'),
                'type' => 'date_range',
                'column' => 'created_at',
                'fields' => ['date_from', 'date_to'],
            ],
            'paid_at_range' => [
                'label' => __('admin.invoices.filters.paid_range'),
                'type' => 'date_range',
                'column' => 'paid_at',
                'fields' => ['paid_from', 'paid_to'],
            ],
        ];
    }

    public function getIndexParams($items, string $translatePrefix)
    {
        $params = parent::getIndexParams($items, $translatePrefix);
        $params['exportFormats'] = InvoiceExporterService::getAvailableFormats();
        $params['dateFrom'] = request()->input('filter.date_from');
        $params['dateTo'] = request()->input('filter.date_to');

        return $params;
    }

    protected function queryIndex(): LengthAwarePaginator
    {
        $allowedFilters = $this->getAllowedSearchFilters();
        if (! in_array($this->filterField, $allowedFilters, true)) {
            $allowedFilters[] = $this->filterField;
        }

        return QueryBuilder::for($this->model)
            ->allowedFilters($allowedFilters)
            ->allowedSorts($this->sorts)
            ->with($this->relations)
            ->orderBy('created_at', 'desc')
            ->paginate($this->perPage)
            ->appends(request()->query());
    }

    public function getMassActions()
    {
        return [
            new MassActionDTO('delete', __('global.delete'), function (Invoice $invoice) {
                abort_if(! $invoice->deleteWithLines(), 409, __('admin.invoices.mass.not_deletable'));
            }),
            new MassActionDTO('complete', __('admin.invoices.mass.complete'), function (Invoice $invoice) {
                $this->abortIfAlready($invoice, Invoice::STATUS_PAID);
                $invoice->complete(false, allowClosed: true);
            }),
            new MassActionDTO('cancel', __('admin.invoices.mass.cancel'), function (Invoice $invoice) {
                $this->abortIfAlready($invoice, Invoice::STATUS_CANCELLED);
                $this->abortIfCreditSpent($invoice);
                $invoice->cancel();
                abort_if($invoice->status === Invoice::STATUS_PAID, 409, __('admin.invoices.mass.paid_meanwhile'));
            }),
            new MassActionDTO('refund', __('admin.invoices.mass.refund'), function (Invoice $invoice) {
                $this->abortIfAlready($invoice, Invoice::STATUS_REFUNDED);
                $this->abortIfCreditSpent($invoice);
                $invoice->refund();
            }),
            new MassActionDTO('fail', __('admin.invoices.mass.fail'), function (Invoice $invoice) {
                $this->abortIfAlready($invoice, Invoice::STATUS_FAILED);
                $this->abortIfCreditSpent($invoice);
                $invoice->fail();
                abort_if($invoice->status === Invoice::STATUS_PAID, 409, __('admin.invoices.mass.paid_meanwhile'));
            }),
        ];
    }

    private function abortIfAlready(Invoice $invoice, string $status): void
    {
        abort_if($invoice->status === $status, 409, __('admin.invoices.mass.already_done'));
    }

    // The page of the invoice says what will be missing before it is closed; the list cannot.
    private function abortIfCreditSpent(Invoice $invoice): void
    {
        abort_if($invoice->creditToTakeBack()[1] > 0, 409, __('admin.invoices.mass.credit_spent'));
    }

    public function store(StoreInvoiceRequest $request)
    {
        $this->checkPermission('create');
        $validatedData = $request->validated();
        $invoice = InvoiceService::createFreshInvoice($validatedData['customer_id'], $validatedData['currency'], 'Created manually by '.auth('admin')->user()->username);

        return $this->storeRedirect($invoice);
    }

    public function deliver(Invoice $invoice, InvoiceItem $invoiceItem)
    {
        $this->checkPermission('update');
        staff_aborts_permission(Permission::DELIVER_SERVICES);
        $this->ensureItemOf($invoice, $invoiceItem);
        if (! $invoiceItem->setRelation('invoice', $invoice)->isDeliverable()) {
            return back()->with('error', __('admin.invoices.not_deliverable'));
        }
        try {
            if (! $invoiceItem->tryDeliver()) {
                return back()->with('error', __('admin.invoices.not_delivered'));
            }

            return back()->with('success', __('admin.invoices.deliveredsuccess'));
        } catch (\Throwable $e) {
            return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
        }
    }

    public function draft(Invoice $invoice, InvoiceDraftRequest $request)
    {
        $this->checkPermission('update');
        if ($invoice->isElectronicallyLocked()) {
            return back()->with('error', __('admin.invoices.draft.notallowed'));
        }
        $validatedData = $request->validated();
        $related = $validatedData['related'];
        $relatedId = $validatedData['related_id'];
        if ($related == 'service') {
            $service = Service::find($relatedId);
            try {
                $invoice->addService($service, ServiceNature::chosen($validatedData));
            } catch (WrongPaymentException $e) {
                return back()->with('error', $e->getMessage());
            }
        } elseif ($related == 'product') {
            $product = Product::find($relatedId);
            if ($product->productType()->data($product) != null) {
                $productData = $product->productType()->data($product)->parameters(new ProductDataDTO($product, [], $validatedData)) + $validatedData;
            } else {
                $productData = $validatedData;
            }
            unset($productData['options']);
            if (array_key_exists('error', $productData)) {
                return back()->with('error', $productData['error']);
            }
            $productData['options'] = $this->processConfigOptions($product, $validatedData['options'] ?? []);
            $add = fn () => $invoice->addProduct($product, $validatedData, $productData);
        } else {
            $validatedData['description'] = $validatedData['description'] ?? '';
            $add = fn () => $invoice->addCustomProduct($validatedData);
        }
        // Checked again once the invoice is held: it may have been issued meanwhile.
        if (isset($add) && ! $invoice->changeLines(fn () => $invoice->isElectronicallyLocked() ? false : $add())) {
            return back()->with('error', __('admin.invoices.draft.notallowed'));
        }

        return back()->with('success', __('admin.invoices.draft.itemadded'));
    }

    public function deleteItem(Invoice $invoice, InvoiceItem $invoiceItem)
    {
        $this->checkPermission('update');
        $this->ensureItemOf($invoice, $invoiceItem);
        if (! $invoice->changeLines(fn () => $invoice->isDraft() && $invoice->items()->findOrFail($invoiceItem->id)->delete())) {
            return back()->with('error', __('admin.invoices.draft.notallowed'));
        }

        return back()->with('success', __('admin.invoices.draft.itemremoved'));
    }

    public function cancelItem(Invoice $invoice, InvoiceItem $invoiceItem)
    {
        $this->checkPermission('update');
        $this->ensureItemOf($invoice, $invoiceItem);
        $cancelled = $invoice->changeLines(function () use ($invoice, $invoiceItem) {
            $stored = $invoice->items()->findOrFail($invoiceItem->id)->setRelation('invoice', $invoice);

            return $stored->isCancellable() ? $stored->cancel() : false;
        });
        if (! $cancelled) {
            return back()->with('error', __('admin.invoices.not_cancellable'));
        }

        return back()->with('success', __('admin.invoices.itemcancelled'));
    }

    public function updateItem(Invoice $invoice, InvoiceItem $invoiceItem, Request $request)
    {
        $this->checkPermission('update');
        $this->ensureItemOf($invoice, $invoiceItem);
        if (! $invoice->isDraft()) {
            return back()->with('error', __('admin.invoices.draft.notallowed'));
        }
        $rules = [
            'quantity' => 'required|integer|min:1',
            'unit_price_ttc' => 'required|numeric|min:0',
            'unit_price_ht' => 'required|numeric|min:0',
            'unit_setup_ht' => 'required|numeric|min:0',
            'unit_setup_ttc' => 'required|numeric|min:0',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:255',
            'coupon_id' => 'nullable',
            'billing' => 'nullable|string|in:'.implode(',', app(RecurringService::class)->getRecurringTypes()),
            ServiceNature::KEY => ServiceNature::rules(),
        ];

        $product = null;
        // What the form does not ask stays on the line: the period of a renewal, the end date of an option.
        $kept = $invoiceItem->data ?? [];
        if ($invoiceItem->relatedType() instanceof Product) {
            $product = $invoiceItem->relatedType();
            $productType = $product->productType();
            if ($productType->data($product) !== null) {
                $productRules = $productType->data($product)->validate();
                $rules = array_merge($rules, $productRules);
                $kept = array_diff_key($kept, $productRules);
            }
            $configOptions = $product->configoptions()->orderBy('sort_order')->get();
            foreach ($configOptions as $configOption) {
                $rules['options.'.$configOption->key] = $configOption->validate();
            }
        }

        $validatedData = Validator::make(OrderForm::input($request, $invoiceItem->data ?? []), $rules)->validate();
        if (($validatedData['billing'] ?? null) === null) {
            unset($validatedData['billing']);
        }
        $nature = ServiceNature::chosen($validatedData);
        unset($validatedData[ServiceNature::KEY]);

        if ($product !== null) {
            if ($product->productType()->data($product) != null) {
                $data = $product->productType()->data($product)->parameters(new ProductDataDTO($product, $invoiceItem->data, $validatedData)) + $validatedData;
            } else {
                $data = $validatedData;
            }
            unset($data['options']);
            if (array_key_exists('error', $data)) {
                return back()->with('error', $data['error']);
            }
            if (array_key_exists('options', $validatedData)) {
                $data['options'] = $this->processConfigOptions($product, $validatedData['options']);
            }
            $validatedData['data'] = $data + $kept;
        } else {
            $validatedData['data'] = $kept;
        }

        if (array_key_exists('billing', $validatedData)) {
            $validatedData['data']['billing'] = $validatedData['billing'];
        }
        $validatedData['data'] = ServiceNature::chosen($invoiceItem->data)?->writeOn($validatedData['data']) ?? $validatedData['data'];
        $validatedData['description'] = $validatedData['description'] ?? '';
        $billing = $validatedData['billing'] ?? $invoiceItem->billing();
        $changed = $invoice->changeLines(function () use ($invoice, $invoiceItem, $validatedData, $nature, $billing) {
            if (! $invoice->isDraft()) {
                return false;
            }
            $stored = $invoice->items()->findOrFail($invoiceItem->id)->fill($validatedData);
            if ($nature !== null) {
                $stored->changeNature($nature);
            }
            /** @var ?Coupon $coupon */
            $coupon = Coupon::find($validatedData['coupon_id'] ?? null);
            $stored->discount = $coupon?->discountArray($stored->unit_price_ht * $stored->quantity, $stored->unit_setup_ht * $stored->quantity, $billing) ?? [];

            return $stored->save();
        });
        if (! $changed) {
            return back()->with('error', __('admin.invoices.draft.notallowed'));
        }

        return back()->with('success', __('admin.invoices.draft.itemupdated'));
    }

    public function show(Invoice $invoice)
    {
        $this->checkPermission('show');
        $invoice->load(['items.invoice', 'logs' => function ($query) {
            $query->with(['staff', 'customer'])->latest();
        }]);
        $params['item'] = $invoice;
        $params['invoice'] = $invoice;
        $params['customer'] = $invoice->customer;
        $params['address'] = $invoice->billing_address;
        $params['fiscalParties'] = $invoice->fiscalPartiesForPdf();
        $params['gateways'] = $this->gateways($invoice);
        $params['countries'] = Countries::names();
        $params['logs'] = $invoice->logs;
        if ($invoice->isDraft()) {
            $params['products'] = $this->products($invoice);
            $params['coupons'] = $this->coupons();
        }

        return $this->showView($params);
    }

    public function config(Invoice $invoice, Request $request)
    {
        $this->checkPermission('update');
        $relatedId = $request->get('related_id');
        $related = $request->get('related');
        $routePath = $this->routePath;
        $translatePrefix = $this->translatePrefix;
        $billing = 'monthly';
        if ($related == 'service') {
            /** @var Product|null $product */
            $service = Service::find($relatedId);
            $product = $service->product;
            $dataHTML = '';
        } elseif ($related == 'product') {
            /** @var Product|null $product */
            $product = Product::find($relatedId);
            $service = null;
            if ($product != null && $product->productType()->data($product) != null) {
                $dataHTML = $product->productType()->data($product)->renderAdmin(new ProductDataDTO($product, $request->all() + ['in_admin' => true, 'customer' => $invoice->customer], [], []));
            } else {
                $dataHTML = '';
            }
        } else {
            // Autre cas de figures
            $product = null;
            $service = null;
            $dataHTML = '';
        }
        if ($product != null) {
            $available = collect($product->pricingIn($invoice->currency));
            if (! $available->contains(fn (ProductPriceDTO $price) => $price->recurring === $billing && $price->price > 0)) {
                $billing = $available->first()?->recurring ?? $billing;
            }
        }
        $coupons = $this->coupons();

        return view($this->viewPath.'.config', compact('coupons', 'relatedId', 'related', 'service', 'billing', 'invoice', 'translatePrefix', 'routePath', 'product', 'dataHTML'));
    }

    public function update(UpdateInvoiceRequest $request, Invoice $invoice)
    {
        $this->checkPermission('update');
        $request->update($invoice);

        return $this->updateRedirect($invoice);
    }

    public function search(Request $request)
    {
        $q = $request->get('q');
        if (filter_var($q, FILTER_VALIDATE_EMAIL)) {
            $customer = Customer::select('id')->where('email', $q)->first();

            return $this->model::where('customer_id', $customer->id)->paginate($this->perPage);
        }

        return $this->model::where('id', $q)->paginate($this->perPage);
    }

    public function pdf(Invoice $invoice)
    {
        $this->checkPermission('show');

        return $invoice->pdf();
    }

    public function regeneratePdf(Invoice $invoice)
    {
        $this->checkPermission('update');
        $invoice->generatePdf(true);

        return back()->with('success', __('admin.invoices.regenerated_pdf_success'));
    }

    public function getCreateParams()
    {
        $params = parent::getCreateParams();
        $request = request();
        $defaultCustomer = null;
        if ($request->query('customer_id')) {
            $defaultCustomer = $request->query('customer_id');
        }
        $params['customers'] = $this->customers();
        $params['currencies'] = collect(currencies())->mapWithKeys(function ($currency) {
            return [$currency['code'] => $currency['code']];
        })->toArray();
        $params['defaultCustomer'] = $defaultCustomer;
        $params['item']->customer_id = $defaultCustomer;

        return $params;
    }

    public function destroy(Invoice $invoice)
    {
        $this->checkPermission('delete');
        abort_if(! $invoice->deleteWithLines(), 404);

        return $this->deleteRedirect($invoice);
    }

    public function export(ExportInvoiceRequest $request): \Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\RedirectResponse
    {
        $this->checkPermission(Permission::EXPORT_INVOICES);

        return $request->export();
    }

    public function payInvoice(Invoice $invoice, Request $request)
    {
        $this->checkPermission('update');
        staff_aborts_permission(Permission::SHOW_PAYMENT_METHODS);
        $validatedData = $request->validate([
            'source' => 'required|string|max:255',
        ]);
        if (! $invoice->canPay()) {
            return back()->with('error', __('client.invoices.invoice_not_payable'));
        }
        try {
            $source = $invoice->customer->getSourceById($validatedData['source']);
        } catch (WrongPaymentException) {
            return back()->with('error', __('store.checkout.payment_method_not_found'));
        } catch (\Exception $e) {
            return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
        }
        try {
            $result = $invoice->customer->payInvoiceWithPaymentMethod($invoice, $source);
            if ($result->success) {
                $result->invoice->update(['paymethod' => $source->gateway_uuid, 'payment_method_id' => $source->id]);

                return back()->with('success', __($result->pending ? 'client.invoices.payment_pending' : 'admin.invoices.paidsuccess'));
            } else {
                return back()->with('error', $result->message);
            }
        } catch (\Exception $e) {
            return back()->with('error', report_failure($e) ?? __('global.unexpected_error'));
        }
    }

    public function validateInvoice(Invoice $invoice)
    {
        $this->checkPermission('create');
        if ($invoice->status != Invoice::STATUS_DRAFT) {
            return back()->with('error', __('admin.invoices.draft.not_in_draft'));
        }
        if ($invoice->items->count() == 0) {
            return back()->with('error', __('admin.invoices.draft.empty'));
        }
        $invoice->status = Invoice::STATUS_PENDING;
        $invoice->save();
        event(new InvoiceCreated($invoice));

        return back()->with('success', __('admin.invoices.draft.validated'));
    }

    public function editInvoice(Invoice $invoice)
    {
        $this->checkPermission('create');
        if ($invoice->status != Invoice::STATUS_PENDING) {
            return back()->with('error', __('admin.invoices.draft.not_in_pending'));
        }
        $invoice->status = Invoice::STATUS_DRAFT;
        $invoice->save();

        return back()->with('success', __('admin.invoices.draft.set_in_draft'));
    }

    public function notify(Invoice $invoice)
    {
        $this->checkPermission('update');
        $invoice->notifyCustomer();

        return back()->with('success', __('admin.invoices.notified'));
    }

    private function customers()
    {
        return Customer::select(['id', 'email', 'firstname', 'lastname'])->get()->mapWithKeys(function (Customer $customer) {
            return [$customer->id => $customer->email];
        });
    }

    private function products(Invoice $invoice)
    {
        $products = Product::getAvailable(true)->pluck('name', 'id')->mapWithKeys(function ($name, $id) {
            return ['product-'.$id => $name];
        });
        foreach (Service::where('customer_id', $invoice->customer_id)->whereNotNull('expires_at')->get() as $service) {
            $products->put('service-'.$service->id, ' #'.$service->id.' '.$service->getInvoiceName());
        }
        $products->put('product-none', __('admin.invoices.customproduct'));

        return $products;
    }

    private function gateways(Invoice $invoice)
    {
        return Gateway::getAvailable(true)->get()->filter(function (Gateway $gateway) use ($invoice) {
            return $gateway->uuid === $invoice->paymethod || GatewayService::accepts($gateway->paymentType(), $invoice->currency);
        })->pluck('name', 'uuid')->mapWithKeys(function ($name, $uuid) {
            return [$uuid => $name];
        })->put($invoice->paymethod, $invoice->gateway->name)->toArray();
    }

    private function coupons()
    {
        $coupons = Coupon::all();
        $coupons = $coupons->pluck('code', 'id')->mapWithKeys(function ($name, $id) {
            return [$id => $name];
        });
        $coupons->put('none', __('global.none'));

        return $coupons;
    }

    /**
     * Process config options similar to BasketRow::saveOptions
     */
    private function processConfigOptions(Product $product, array $options): array
    {
        $configOptions = $product->configoptions()->orderBy('sort_order')->get();
        $keys = $configOptions->pluck('key')->toArray();
        $saved = [];
        foreach ($options as $key => $value) {
            if ($value === null || ! in_array($key, $keys) || $value === '' || $value === '0') {
                unset($saved[$key]);
            } else {
                $saved[$key] = $value;
            }
        }

        return $saved;
    }

    // The state checks are made on {invoice}: the item must belong to it.
    private function ensureItemOf(Invoice $invoice, InvoiceItem $invoiceItem): void
    {
        abort_if((int) $invoiceItem->invoice_id !== (int) $invoice->id, 404);
    }
}
