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

namespace App\Events;

use App\Models\Provisioning\Service;

class GameHostingChangedEvent
{
    public Service $service;

    public string $action;

    public string $domain;

    protected string $name = 'gamehosting.event';

    public function __construct(Service $service, string $action, string $domain)
    {
        $this->service = $service;
        $this->action = $action;
        $this->domain = $domain;
    }
}
