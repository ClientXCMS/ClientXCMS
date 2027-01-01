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

namespace App\Policies;

use App\Models\Account\Customer;
use App\Models\Provisioning\Service;
use Illuminate\Auth\Access\Response;

class ServicePolicy
{
    /** The owner, or a sub-user who was given this permission on the service. */
    public function access(Customer $customer, Service $service, string $permission = 'service.show'): Response
    {
        return $customer->hasServicePermission($service, $permission) ? Response::allow() : Response::denyAsNotFound();
    }

    /** The owner alone, for what is never delegated. */
    public function own(Customer $customer, Service $service): Response
    {
        return $service->customer_id === $customer->id && $service->status !== Service::STATUS_HIDDEN ? Response::allow() : Response::denyAsNotFound();
    }
}
