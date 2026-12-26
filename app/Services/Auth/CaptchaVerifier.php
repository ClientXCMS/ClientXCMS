<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Services\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CaptchaVerifier
{
    /** Form field and verification address of each captcha_driver. */
    private const PROVIDERS = [
        'recaptcha' => ['g-recaptcha-response', 'https://www.google.com/recaptcha/api/siteverify'],
        'hcaptcha' => ['h-captcha-response', 'https://api.hcaptcha.com/siteverify'],
        'cloudflare' => ['cf-turnstile-response', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'],
    ];

    /** Error codes that a new attempt of the visitor does not solve. */
    private const PROVIDER_ERRORS = ['missing-input-secret', 'invalid-input-secret', 'sitekey-secret-mismatch', 'not-using-dummy-passcode', 'internal-error'];

    private const CONNECT_TIMEOUT = 3;

    private const TIMEOUT = 5;

    /** @return list<string> */
    public static function drivers(): array
    {
        return array_keys(self::PROVIDERS);
    }

    public static function field(string $driver): ?string
    {
        return self::PROVIDERS[$driver][0] ?? null;
    }

    /**
     * @return bool|null null when the provider could not tell, which is logged
     */
    public function verify(string $driver, string $token, ?string $ip): ?bool
    {
        $secret = setting('captcha_secret_key');
        if (blank($secret)) {
            return $this->unavailable($driver, ['reason' => 'missing secret key']);
        }
        $data = ['secret' => $secret, 'response' => $token];
        if ($driver === 'recaptcha') {
            $data['remoteip'] = $ip;
        }

        try {
            $response = Http::asForm()->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)->post(self::PROVIDERS[$driver][1], $data);
        } catch (ConnectionException $e) {
            return $this->unavailable($driver, ['reason' => $e->getMessage()]);
        }

        $success = $response->json('success');
        $errors = (array) $response->json('error-codes');
        if (! is_bool($success) || $response->serverError() || array_intersect(self::PROVIDER_ERRORS, $errors) !== []) {
            return $this->unavailable($driver, ['status' => $response->status(), 'errors' => $errors]);
        }

        return $success && $response->successful();
    }

    private function unavailable(string $driver, array $context): null
    {
        logger()->warning('The captcha could not be verified, the request was refused.', ['driver' => $driver] + $context);

        return null;
    }
}
