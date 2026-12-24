<?php

namespace App\Http\Controllers\Front;

use App\Core\Domain\Nameserver;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Exceptions\ExternalApiException;
use App\Http\Controllers\Controller;
use App\Models\Provisioning\Service;
use App\Services\Domain\DomainRegistrarManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DomainManagementController extends Controller
{
    /**
     * Standard DNS record types. Anything outside this list either is not
     * supported by mainstream resolvers or only makes sense for niche
     * use-cases that we do not let users wire through the storefront.
     */
    public const ALLOWED_DNS_TYPES = ['A', 'AAAA', 'MX', 'CNAME', 'TXT', 'NS', 'SRV', 'CAA'];

    public function nameservers(Request $request, Service $service)
    {
        $this->authorizeService($service);
        $request->merge(['nameservers' => Nameserver::normalizeAll($request->input('nameservers', []))]);
        $validated = $request->validate([
            'nameservers' => 'required|array|min:2|max:8',
            'nameservers.*' => ['required', 'string', 'distinct', 'max:253', Nameserver::RULE],
        ]);
        $result = app(DomainRegistrarManager::class)->fromService($service)->updateNameservers($service, $validated['nameservers']);

        return $this->answer($result);
    }

    public function storeDns(Request $request, Service $service)
    {
        $this->authorizeService($service);
        $validated = $request->validate([
            'type' => ['required', 'string', \Illuminate\Validation\Rule::in(self::ALLOWED_DNS_TYPES)],
            'name' => 'required|string|max:253',
            'value' => 'required|string|max:500',
            'ttl' => 'nullable|integer|min:60|max:86400',
        ]);
        $result = app(DomainRegistrarManager::class)->fromService($service)->createDnsRecord($service, $validated);

        return $this->answer($result);
    }

    public function destroyDns(Service $service, string $record)
    {
        $this->authorizeService($service);
        $result = app(DomainRegistrarManager::class)->fromService($service)->deleteDnsRecord($service, $record);

        return $this->answer($result);
    }

    private function answer(ServiceStateChangeDTO $result): RedirectResponse
    {
        if ($result->success) {
            return back()->with('success', $result->message);
        }
        report_failure(new ExternalApiException($result->message));

        return back()->with('error', __('client.alerts.power_error'));
    }

    /**
     * Every action of this controller changes the domain at the registrar: viewing the service is not enough.
     * A sub-user needs the "manage the service options" permission, and the service must be active (a suspended,
     * expired or cancelled domain must not be re-pointed by its owner).
     */
    private function authorizeService(Service $service): void
    {
        $customer = auth('web')->user();
        if (! $customer->hasServicePermission($service, 'service.show') || $service->type !== 'domain') {
            abort(404);
        }
        if (! $customer->hasServicePermission($service, 'service.options') || ! $service->isActivated()) {
            abort(403);
        }
    }
}
