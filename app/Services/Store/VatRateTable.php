<?php

namespace App\Services\Store;

class VatRateTable
{
    public const DEFAULT_UNLISTED = 20;

    private static ?array $delivered = null;

    public function percentFor(string $iso): int|float
    {
        return $this->inForce()[strtoupper($iso)]['rate'] ?? $this->unlisted();
    }

    public function unlisted(): int|float
    {
        $rate = setting('store_vat_rate_unlisted');

        return is_numeric($rate) ? $rate + 0 : self::DEFAULT_UNLISTED;
    }

    /**
     * The latest rate that has started, for each listed country.
     *
     * @return array<string, array{country: string, rate: int|float, from: string, source: string}>
     */
    public function inForce(): array
    {
        $today = now()->toDateString();
        $rates = [];
        // On the same date, a correction comes last and wins.
        foreach ([...self::delivered(), ...$this->corrections()] as $line) {
            if ($line['from'] <= $today && $line['from'] >= ($rates[$line['country']]['from'] ?? '')) {
                $rates[$line['country']] = $line;
            }
        }

        return $rates;
    }

    /** @return list<array{country: string, rate: int|float, from: string, source: string}> */
    public function corrections(): array
    {
        $lines = json_decode((string) setting('store_vat_rate_corrections'), true);

        return array_values(array_filter(is_array($lines) ? $lines : [], fn ($line) => is_array($line) && isset($line['country'], $line['rate'], $line['from'], $line['source'])));
    }

    /**
     * The lines of the settings form as sent, less the empty ones, by their position.
     */
    public static function typed(mixed $lines): mixed
    {
        if (! is_array($lines)) {
            return $lines;
        }

        return array_map(
            fn ($line) => is_array($line) && is_string($line['country'] ?? null) ? ['country' => strtoupper(trim($line['country']))] + $line : $line,
            array_filter($lines, fn ($line) => ! is_array($line) || array_filter($line, 'filled') !== [])
        );
    }

    /** What the setting stores for these lines. */
    public static function encode(array $lines): ?string
    {
        return $lines === [] ? null : json_encode(array_map(fn (array $line) => ['rate' => (float) $line['rate']] + $line, array_values($lines)), JSON_THROW_ON_ERROR);
    }

    private static function delivered(): array
    {
        return self::$delivered ??= json_decode(file_get_contents(resource_path('vat_rates.json')), true, flags: JSON_THROW_ON_ERROR)['rates'];
    }
}
