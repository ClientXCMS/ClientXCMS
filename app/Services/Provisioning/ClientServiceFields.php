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

use App\Http\Middleware\WithoutCredentials;
use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The data of a service as the client API returns it. A field its product type does not declare
 * (see AbstractProductData::clientFields()) is still returned, and named in the log once a day.
 * A field that names a credential is left out at any depth, declared or not, and named in the log the same way.
 */
class ClientServiceFields
{
    public const UNDECLARED = 'api.client.service_fields_undeclared';

    public const WITHHELD = 'api.client.service_credentials_withheld';

    public function for(Service $service, Customer $viewer): array
    {
        $data = (array) ($service->data ?? []);
        unset($data['auth_code_encrypted']);
        // The owner typed the code and needs it until the transfer is submitted, nobody else does.
        if ($service->customer_id !== $viewer->id || ! empty($data['transfer_submitted']) || ! empty($data['registrar_id'])) {
            unset($data['auth_code']);
        }
        $withheld = [];
        $data = $this->withoutCredentials($data, $withheld, ['auth_code']);
        $this->report(self::WITHHELD, $service, array_unique($withheld));
        // The stored texts are the registrar's replies, meant for the staff.
        if (isset($data['dns_initialization']['error'])) {
            $data['dns_initialization']['error'] = __('client.alerts.power_error');
        }
        if (isset($data['transfer_error'])) {
            $data['transfer_error'] = __('client.alerts.power_error');
        }
        $this->report(self::UNDECLARED, $service, array_keys($data), fn () => $this->declaredFields($service));

        return $data;
    }

    private function withoutCredentials(array $data, array &$withheld, array $kept = []): array
    {
        foreach ($data as $name => $value) {
            if (WithoutCredentials::namesCredential($name) && ! in_array($name, $kept, true)) {
                $withheld[] = $name;
                unset($data[$name]);
            } elseif (is_array($value)) {
                $data[$name] = $this->withoutCredentials($value, $withheld);
            }
        }

        return $data;
    }

    private function report(string $message, Service $service, array $fields, ?callable $expected = null): void
    {
        sort($fields);
        if ($fields === [] || ! Cache::add('client-service-fields:'.sha1($message.' '.$service->type.' '.implode(' ', $fields)), true, now()->addDay())) {
            return;
        }
        $fields = array_values(array_diff($fields, $expected === null ? [] : rescue($expected, [])));
        if ($fields !== []) {
            Log::warning($message, ['type' => $service->type, 'fields' => $fields]);
        }
    }

    private function declaredFields(Service $service): array
    {
        $handler = $service->productType()->data($service->product);

        return $handler !== null && method_exists($handler, 'clientFields') ? $handler->clientFields() : [];
    }
}
