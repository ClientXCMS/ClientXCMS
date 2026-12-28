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

namespace App\Http\Controllers\Admin\Store;

use App\Exceptions\PaymentConfigException;
use App\Http\Controllers\Controller;
use App\Models\Admin\Permission;
use App\Models\Billing\Gateway;
use App\Services\Store\GatewayService;
use App\Support\SecretInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class GatewayController extends Controller
{
    public function config()
    {
        staff_aborts_permission(Permission::MANAGE_GATEWAYS);
        $parameters = request()->route()->parameters();
        $uuid = $parameters['uuid'];
        $gateway = Gateway::where('uuid', $uuid)->firstOrFail();
        $paymentType = $gateway->paymentType();
        $config = $paymentType->configForm();
        $statusOptions = [
            'hidden' => __('global.hidden'),
            'active' => __('global.active'),
            'unreferenced' => __('global.unreferenced'),
        ];

        return view('admin.settings.store.gateways.config', compact('config', 'gateway', 'statusOptions'));
    }

    public function saveConfig(Request $request, Gateway $gateway)
    {
        staff_aborts_permission(Permission::MANAGE_GATEWAYS);
        $paymentType = $gateway->paymentType();
        $this->validate($request, ['status' => ['required', Rule::in(['hidden', 'active', 'unreferenced'])], 'name' => 'required|max:255', 'minimal_amount' => 'nullable|numeric|min:0']);
        if ($request->status !== 'hidden') {
            // A gateway that implements the contract without the base class may not declare its secrets.
            $secrets = method_exists($paymentType, 'savedSecrets') ? $paymentType->savedSecrets() : [];
            $validated = Validator::make(SecretInput::fill($request, $secrets), $paymentType->validate())->validate();
            try {
                $paymentType->saveConfig($validated);
            } catch (PaymentConfigException $e) {
                return redirect()->back()->withInput($request->except(['_token', '_method', SecretInput::CLEAR, ...array_keys($secrets)]))->with('error', $e->getMessage());
            }
        }
        $gateway->update($request->only(['status', 'name', 'minimal_amount']));
        GatewayService::forgotAvailable();

        return redirect()->back()->with('success', __('admin.settings.store.gateways.success'));
    }
}
