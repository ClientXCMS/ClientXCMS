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
use App\Models\Account\CustomerAccountInvitation;
use Illuminate\Auth\Access\Response;

class CustomerAccountInvitationPolicy
{
    public function update(Customer $customer, CustomerAccountInvitation $invitation): Response
    {
        return $invitation->owner_customer_id === $customer->id ? Response::allow() : Response::denyAsNotFound();
    }
}
