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

namespace App\Events\Core\Service;

use App\Models\Provisioning\Service;

class ServiceChangeBillingEvent extends ServiceEvent
{
    public string $billing;

    public function __construct(Service $service, string $billing)
    {
        parent::__construct($service);
        $this->billing = $billing;
    }
}
