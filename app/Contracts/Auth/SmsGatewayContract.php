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

namespace App\Contracts\Auth;

interface SmsGatewayContract
{
    public function send(string $to, string $message): void;

    public function name(): string;

    public function rules(array $data): array;
}
