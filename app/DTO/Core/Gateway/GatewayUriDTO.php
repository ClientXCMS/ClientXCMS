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

namespace App\DTO\Core\Gateway;

use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;

class GatewayUriDTO
{
    public Gateway $gateway;

    public string $cancelUri;

    public string $returnUri;

    public string $notificationUri;

    public function __construct(Gateway $gateway, Invoice $invoice)
    {
        $this->gateway = $gateway;
        $this->cancelUri = route('gateways.cancel', ['gateway' => $gateway->uuid, 'invoice' => $invoice]);
        $this->returnUri = route('gateways.return', ['gateway' => $gateway->uuid, 'invoice' => $invoice]);
        $this->notificationUri = route('gateways.notification', ['gateway' => $gateway->uuid]);
    }
}
