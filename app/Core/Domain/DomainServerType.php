<?php

namespace App\Core\Domain;

use App\Abstracts\AbstractServerType;
use App\Contracts\Provisioning\ImportServiceInterface;
use App\Contracts\Provisioning\ServerTypeInterface;
use App\DTO\Provisioning\ConnectionResponse;
use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Account\Customer;
use App\Models\Billing\ConfigOption;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Domain\DomainRegistrarManager;
use App\Services\Store\RecurringService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Arr;

class DomainServerType extends AbstractServerType implements ServerTypeInterface
{
    public function uuid(): string
    {
        return 'domain';
    }

    public function title(): string
    {
        return __('provisioning.domain_manager.server_type');
    }

    public function findServer(Product $product): ?Server
    {
        $serverId = $product->getMetadata('domain_server_id');
        if ($serverId) {
            return Server::where('type', $this->uuid())->find($serverId);
        }

        return Server::where('type', $this->uuid())->where('status', 'active')->first();
    }

    public function testConnection(array $params): ConnectionResponse
    {
        $registrar = app(DomainRegistrarManager::class)->get($params['hostname'] ?? $params['address'] ?? null);
        if ($registrar === null) {
            return new ConnectionResponse(new Response(404, [], 'Domain registrar not found'));
        }

        return $registrar->testConnection($params);
    }

    public function validate(): array
    {
        return [
            'hostname' => 'required|string',
            'address' => 'nullable|string',
            'username' => 'nullable|string',
            'password' => 'nullable|string',
        ];
    }

    public function createAccount(Service $service): ServiceStateChangeDTO
    {
        $registrar = app(DomainRegistrarManager::class)->fromService($service);
        if ($registrar === null) {
            return new ServiceStateChangeDTO($service, false, 'Domain registrar not found');
        }

        $operation = ($service->data ?? [])['operation'] ?? 'register';
        $submitted = ! empty(($service->data ?? [])['registrar_id']) || ($operation === 'transfer' && ! empty(($service->data ?? [])['transfer_submitted']));
        if ($submitted) {
            $result = new ServiceStateChangeDTO($service, true, 'Domain operation already submitted');
        } elseif ($operation === 'transfer') {
            $result = $registrar->supportsTransfer()
                ? $registrar->transfer($service)
                : new ServiceStateChangeDTO($service, false, 'Domain transfer is not supported by this registrar');
        } else {
            $result = $registrar->register($service);
        }
        if ($result->success && ! $submitted) {
            $service->startRegistrarMonths();
        }
        if ($operation === 'register' && $result->success && ! empty(($service->data ?? [])['apply_default_dns'])) {
            try {
                \App\Jobs\Domain\InitializeDomainDns::dispatch($service->id)->afterCommit();
            } catch (\Throwable $e) {
                $service->data = array_merge($service->data ?? [], ['dns_initialization' => ['status' => 'failed', 'error' => 'DNS job could not be queued']]);
                $service->save();
                report($e);
            }
        }

        return $result;
    }

    public function suspendAccount(Service $service): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, true, 'Domain suspension is not supported');
    }

    public function unsuspendAccount(Service $service): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, true, 'Domain unsuspension is not supported');
    }

    public function expireAccount(Service $service): ServiceStateChangeDTO
    {
        $data = $service->data ?? [];
        $data['registrar_status'] = 'expired';
        $service->data = $data;

        return new ServiceStateChangeDTO($service, true, 'Domain expired');
    }

    public function onRenew(Service $service): ServiceStateChangeDTO
    {
        $registrar = app(DomainRegistrarManager::class)->fromService($service);
        if ($registrar === null) {
            return new ServiceStateChangeDTO($service, false, 'Domain registrar not found');
        }

        // The registrar follows a paid renewal, once and for the period of the invoice line.
        $billing = $service->renewingBilling;
        if ($billing === null) {
            return new ServiceStateChangeDTO($service, false, 'No paid renewal in progress, the registrar is not called');
        }
        $service->renewingBilling = null;
        $months = app(RecurringService::class)->get($billing)['months'] ?? 12;
        $years = max(1, (int) ceil($months / 12));
        // Taken away during the call: an end date found afterwards is the one that the registrar stored.
        $known = Arr::only($service->data ?? [], 'expires_at');
        $service->data = Arr::except($service->data ?? [], 'expires_at');
        $result = null;
        try {
            $result = $registrar->renew($service, $years);
        } finally {
            $local = $result?->success ? ['expires_at' => optional($service->expires_at)->toDateString()] : $known;
            if (! isset($service->data['expires_at'])) {
                $service->data = array_merge($service->data ?? [], $local);
            }
        }
        if ($result->success) {
            $service->save();
        }

        return $result;
    }

    public function changePassword(Service $service, ?string $password = null): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, false, 'Domain password change is not supported');
    }

    public function changeName(Service $service, ?string $name = null): ?ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, false, 'Domain name change is not supported');
    }

    public function importService(): ?ImportServiceInterface
    {
        return null;
    }

    public function upgradeService(Service $service, Product $product): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, false, 'Domain upgrade is not supported');
    }

    public function addOption(Service $service, ConfigOption $configOption): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, true, 'Domain option added');
    }

    public function changeCustomer(Service $service, Customer $customer): ServiceStateChangeDTO
    {
        return new ServiceStateChangeDTO($service, true, 'Domain customer changed locally');
    }

    public function getSupportedOptions(): array
    {
        return ['nameservers', 'dns'];
    }
}
