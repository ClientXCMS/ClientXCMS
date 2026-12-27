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

namespace App\Events\Core\Customer;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CanBlocked::reactivate() once the ban / suspension metadata is removed.
 */
class CustomerReactivated
{
    use Dispatchable;

    public function __construct(
        public readonly Model $customer,
        public readonly bool $wasBanned,
    ) {}
}
