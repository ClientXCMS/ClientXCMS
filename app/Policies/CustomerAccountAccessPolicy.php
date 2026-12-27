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
