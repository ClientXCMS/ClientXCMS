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

class TwilioSmsGateway implements SmsGatewayContract
{
    public function send(string $to, string $message): void
    {
        $sid = (string) setting('mfa_sms_twilio_sid');
        $token = (string) setting('mfa_sms_twilio_token');
        $from = (string) setting('mfa_sms_twilio_from');

        if ($sid === '' || $token === '' || $from === '') {
            throw new \RuntimeException('Twilio SMS gateway is missing credentials.');
        }

        $url = sprintf('https://api.twilio.com/2010-04-01/Accounts/%s/Messages.json', urlencode($sid));
        $response = \Http::asForm()
            ->withBasicAuth($sid, $token)
            ->timeout(8)
            ->post($url, [
                'To' => $to,
                'From' => $from,
                'Body' => $message,
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Twilio SMS send failed: HTTP '.$response->status());
        }
    }

    public function name(): string
    {
        return 'twilio';
    }

    public function rules(array $data): array
    {
        return [
            'mfa_sms_twilio_sid' => 'required|string',
            'mfa_sms_twilio_token' => 'required|string',
            'mfa_sms_twilio_from' => 'required|string',
        ];
    }
}
