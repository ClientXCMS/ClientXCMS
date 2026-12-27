<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * This source code is released under the MIT License.
 * See the LICENSE file distributed with this source code.
 *
 * Year: 2025
 */

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Services\Store\GatewayService;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $servicesCount = Service::accessibleBy($user)->where('status', '!=', Service::STATUS_HIDDEN)->count();
        $invoicesCount = Invoice::accessibleBy($user)->where('status', '!=', 'draft')->count();
        $pending = Invoice::accessibleBy($user)->where('status', Invoice::STATUS_PENDING)->count();
        $ticketsCount = auth()->user()->tickets()->count();
        $services = Service::accessibleBy($user)->orderBy('created_at', 'desc')->whereNot('status', Service::STATUS_HIDDEN)->limit(5)->get();
        $tickets = auth()->user()->tickets()->orderBy('created_at', 'desc')->limit(5)->get();
        $invoices = Invoice::accessibleBy($user)->where('status', '!=', Invoice::STATUS_DRAFT)->orderBy('created_at', 'desc')->limit(5)->paginate();
        $serviceFilters = Service::FILTERS;
        $invoiceFilters = Invoice::FILTERS;
        $gateways = GatewayService::getAvailable();

        return view('front.client.index', compact('gateways', 'tickets', 'services', 'services', 'invoices', 'ticketsCount', 'pending', 'servicesCount', 'invoicesCount', 'serviceFilters', 'invoiceFilters'));
    }

    public function onboarding(Request $request)
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return redirect()->route('front.client.index');
        }

        return view('front.auth.onboarding', ['email' => auth()->user()->email]);
    }
}
