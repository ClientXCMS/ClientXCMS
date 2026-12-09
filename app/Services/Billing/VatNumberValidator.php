<?php

namespace App\Services\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Checks an EU VAT number against the European Commission's VIES service.
 */
class VatNumberValidator
{
    public const VALID = 'valid';

    public const INVALID = 'invalid';

    public const UNAVAILABLE = 'unavailable';

    public const ENDPOINT = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

    private const TIMEOUT = 5;

    private const CACHE_TTL = 86400;

    /**
     * Prefixes VIES knows: the member states (Greece as EL) and Northern Ireland (XI).
     */
    public const VIES_PREFIXES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI',
    ];

    public static function isEnabled(): bool
    {
        return (bool) setting('billing_vies_check', true);
    }

    /**
     * Whether the number starts with a prefix VIES can check.
     */
    public function supports(?string $vatNumber): bool
    {
        return in_array(substr($this->normalize($vatNumber), 0, 2), self::VIES_PREFIXES, true);
    }

    /**
     * One of VALID, INVALID or UNAVAILABLE. Only definitive answers are cached, so an outage is retried.
     */
    public function check(string $vatNumber): string
    {
        $vatNumber = $this->normalize($vatNumber);
        if (! $this->supports($vatNumber)) {
            return self::INVALID;
        }

        $cacheKey = 'vies_vat_number_'.$vatNumber;
        $cached = Cache::get($cacheKey);
        if (in_array($cached, [self::VALID, self::INVALID], true)) {
            return $cached;
        }

        $result = $this->query(substr($vatNumber, 0, 2), substr($vatNumber, 2));
        if ($result !== self::UNAVAILABLE) {
            Cache::put($cacheKey, $result, self::CACHE_TTL);
        }

        return $result;
    }

    public function normalize(?string $vatNumber): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $vatNumber));
    }

    private function query(string $countryCode, string $number): string
    {
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->post(self::ENDPOINT, ['countryCode' => $countryCode, 'vatNumber' => $number]);
        } catch (\Throwable $exception) {
            Log::warning('VIES is unreachable, the VAT number is accepted without validation.', [
                'vat_number' => $countryCode.$number,
                'error' => $exception->getMessage(),
            ]);

            return self::UNAVAILABLE;
        }

        // VIES answers 200 with errorWrappers (e.g. MS_UNAVAILABLE) when a member state's register is down.
        if (! $response->successful() || ! is_bool($response->json('valid')) || filled($response->json('errorWrappers'))) {
            Log::warning('VIES did not give a definitive answer, the VAT number is accepted without validation.', [
                'vat_number' => $countryCode.$number,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            return self::UNAVAILABLE;
        }

        return $response->json('valid') ? self::VALID : self::INVALID;
    }
}
