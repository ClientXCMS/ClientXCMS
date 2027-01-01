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

namespace App\Services\Auth\Sms;

use App\Contracts\Auth\SmsGatewayContract;

class LogSmsGateway implements SmsGatewayContract
{
    public function send(string $to, string $message): void
    {
        logger()->info('mfa.sms.log_driver', [
            'to' => $this->mask($to),
            'body_chars' => strlen($message),
        ]);
    }

    public function name(): string
    {
        return 'log';
    }

    public function rules(array $data): array
    {
        return [];
    }

    private function mask(string $to): string
    {
        $len = strlen($to);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return substr($to, 0, 2).str_repeat('*', max(0, $len - 4)).substr($to, -2);
    }
}
