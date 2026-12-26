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

namespace App\Http\Controllers\Front\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Permission;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Services\Store\GatewayService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Psr\SimpleCache\InvalidArgumentException;

class PaymentMethodController extends \App\Http\Controllers\Controller
{
    public function index()
    {
        $gateways = GatewayService::getAvailable();
        $customer = auth()->user();
        $gatewaysOptions = collect($gateways)->filter(function ($gateway) {
            return $gateway->uuid != 'balance';
        })->mapWithKeys(function ($gateway) {
            return [$gateway->uuid => $gateway->name];
        });
        $sources = collect($gateways)->map(function ($gateway) use ($customer) {
            return $gateway->paymentType()->getSources($customer);
        })->flatten();
        $gateways = collect($gateways)->filter(function ($gateway) {
            return ! empty($gateway->paymentType()->sourceForm());
        });
        $subscribableServices = $customer->services->filter(function ($service) {
            return $service->canSubscribe();
        });
        $paidInvoicesWithPaymentMethod = $customer->invoices()->where('status', 'paid')->whereNotNull('payment_method_id')->get();

        return view('front.billing.payment-methods.index', compact('paidInvoicesWithPaymentMethod', 'subscribableServices', 'gateways', 'sources', 'gatewaysOptions'));
    }

    public function add(Gateway $gateway, Request $request)
    {
        if (empty($gateway->paymentType()->sourceForm())) {
            return back()->with('error', __('client.payment-methods.errors.not_supported'));
        }
        try {
            $add = $gateway->paymentType()->addSource($request);
            if ($add instanceof RedirectResponse) {
                return $add;
            }
            Cache::delete('payment_methods_'.auth('web')->id());

            return back()->with('success', __('client.payment-methods.success'));
        } catch (\Exception $e) {
            report_failure($e);

            return back()->with('error', __('client.payment-methods.errors.generic'));
        }
    }

    // The signed-in customer, or the one named by a staff member who may both see the methods and edit the account.
    private function ownerOfTheMethod(Request $request): Customer
    {
        if ($request->has('customer_id')) {
            abort_unless(staff_has_permission(Permission::SHOW_PAYMENT_METHODS) && staff_has_permission(Permission::MANAGE_CUSTOMERS), 404);
            $customer = Customer::find($request->integer('customer_id'));
        } else {
            $customer = auth('web')->user();
        }
        abort_if($customer === null, 404);

        return $customer;
    }

    public function default(Request $request, string $source)
    {
        $customer = $this->ownerOfTheMethod($request);
        $gateways = GatewayService::getAvailable();
        $gateway = collect($gateways)->first(function ($gateway) use ($source, $customer) {
            return $gateway->paymentType()->getSource($customer, $source);
        });
        if (! $gateway) {
            return back()->with('error', __('client.payment-methods.errors.not_found'));
        }
        $customer->setDefaultPaymentMethod($source);

        return back()->with('success', __('client.payment-methods.defaultsucces'));
    }

    public function delete(Request $request, string $source)
    {
        $customer = $this->ownerOfTheMethod($request);
        $source = $customer->paymentMethods()->where('id', $source)->first();
        if (! $source) {
            return back()->with('error', __('client.payment-methods.errors.not_found'));
        }
        $gateway = Gateway::where('uuid', $source->gateway_uuid)->first();
        if (! $gateway) {
            return back()->with('error', __('client.payment-methods.errors.not_found'));
        }
        try {
            $gateway->paymentType()->removeSource($source);
        } catch (\Exception $e) {
            report_failure($e);

            return back()->with('error', __('client.payment-methods.errors.generic'));
        }
        try {
            Cache::delete('payment_methods_'.$customer->id);
        } catch (InvalidArgumentException $e) {
        }

        return back()->with('success', __('client.payment-methods.deleted'));
    }

    public function pay(Request $request, Invoice $invoice)
    {
        $this->authorize('access', [$invoice, 'invoice.pay']);
        if (($refusal = $invoice->refusePayment()) !== null) {
            return back()->with('error', $refusal);
        }

        $source = $request->get('paymentmethod', '');
        try {
            // Resolved on the signed-in customer, as at checkout: a sub-user never spends the owner's saved means.
            $source = auth('web')->user()->getSourceById($source);
            $result = auth('web')->user()->payInvoiceWithPaymentMethod($invoice, $source);
            if ($result->success) {
                $result->invoice->update(['paymethod' => $source->gateway_uuid, 'payment_method_id' => $source->id]);

                return back()->with('success', __($result->pending ? 'client.invoices.payment_pending' : 'admin.invoices.paidsuccess'));
            } else {
                return back()->with('error', __('client.alerts.invoice_payment_failed'));
            }
        } catch (\Exception $e) {
            report_failure($e);

            return back()->with('error', __('client.payment-methods.errors.generic'));
        }
    }
}
