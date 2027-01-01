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

class ServiceChangeNameEvent extends ServiceEvent
{
    public string $name;

    public function __construct(\App\Models\Provisioning\Service $service, string $name)
    {
        parent::__construct($service);
        $this->name = $name;
    }
}
