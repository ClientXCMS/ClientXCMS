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
use App\Models\Account\CustomerAccountAccess;
use Illuminate\Auth\Access\Response;

class CustomerAccountAccessPolicy
{
    public function update(Customer $customer, CustomerAccountAccess $access): Response
    {
        return $access->owner_customer_id === $customer->id ? Response::allow() : Response::denyAsNotFound();
    }

    /** The owner takes the access back, or the sub-user gives it up. */
    public function delete(Customer $customer, CustomerAccountAccess $access): Response
    {
        return in_array($customer->id, [$access->owner_customer_id, $access->sub_customer_id], true) ? Response::allow() : Response::denyAsNotFound();
    }
}
