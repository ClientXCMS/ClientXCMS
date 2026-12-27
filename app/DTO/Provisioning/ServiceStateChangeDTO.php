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

namespace App\DTO\Provisioning;

use App\Models\Provisioning\Service;
use App\Support\ServerMessage;
use Carbon\Carbon;

class ServiceStateChangeDTO
{
    public Service $service;

    public bool $success;

    public string $message;

    public Carbon $created_at;

    public array $data = [];

    public function __construct(Service $service, bool $success, string $message, array $data = [])
    {
        $this->service = $service;
        $this->success = $success;
        $this->message = $success ? $message : ServerMessage::clean($message);
        $this->created_at = Carbon::now();
        $this->data = $data;
    }
}
