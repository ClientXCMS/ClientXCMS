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

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ServiceDelivered extends ServiceEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public ServiceStateChangeDTO $dto;

    public function __construct(Service $invoice, ServiceStateChangeDTO $dto)
    {
        parent::__construct($invoice);
        $this->dto = $dto;
    }
}
