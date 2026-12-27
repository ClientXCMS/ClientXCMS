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

namespace App\Exceptions;

use App\Models\Provisioning\Service;

class ServiceDeliveryException extends \Exception
{
    private Service $service;

    public function __construct(string $message, Service $service, int $code)
    {
        parent::__construct('Service delivery Exception : '.$message, $code, null);
        $this->service = $service;
    }
}
