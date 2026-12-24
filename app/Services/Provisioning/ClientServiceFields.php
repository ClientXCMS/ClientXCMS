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

namespace App\Services\Provisioning;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The data of a service as the client API returns it. A field its product type does not declare
 * (see AbstractProductData::clientFields()) is still returned, and named in the log once a day.
 */
class ClientServiceFields
{
    public const UNDECLARED = 'api.client.service_fields_undeclared';

    public function for(Service $service, Customer $viewer): array
    {
        $data = (array) ($service->data ?? []);
        unset($data['auth_code_encrypted']);
        // The owner typed the code and needs it until the transfer is submitted, nobody else does.
        if ($service->customer_id !== $viewer->id || ! empty($data['transfer_submitted']) || ! empty($data['registrar_id'])) {
            unset($data['auth_code']);
        }
        // The stored texts are the registrar's replies, meant for the staff.
        if (isset($data['dns_initialization']['error'])) {
            $data['dns_initialization']['error'] = __('client.alerts.power_error');
        }
        if (isset($data['transfer_error'])) {
            $data['transfer_error'] = __('client.alerts.power_error');
        }
        $this->reportUndeclared($service, array_keys($data));

        return $data;
    }

    private function reportUndeclared(Service $service, array $fields): void
    {
        sort($fields);
        if ($fields === [] || ! Cache::add('client-service-fields:'.sha1($service->type.' '.implode(' ', $fields)), true, now()->addDay())) {
            return;
        }
        $undeclared = array_values(array_diff($fields, rescue(fn () => $this->declaredFields($service), [])));
        if ($undeclared !== []) {
            Log::warning(self::UNDECLARED, ['type' => $service->type, 'fields' => $undeclared]);
        }
    }

    private function declaredFields(Service $service): array
    {
        $handler = $service->productType()->data($service->product);

        return $handler !== null && method_exists($handler, 'clientFields') ? $handler->clientFields() : [];
    }
}
