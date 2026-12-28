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
