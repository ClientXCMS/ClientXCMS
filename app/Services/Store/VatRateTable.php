<?php

namespace App\Services\Store;

use App\Helpers\Countries;
use App\Services\Billing\VatNumberValidator;

class VatRateTable
{
    public const DEFAULT = 20;

    private const FRENCH_DEPARTMENTS = ['GF', 'GP', 'MQ', 'RE', 'YT'];

    private const UNDER_FRENCH_NUMBER = [...self::FRENCH_DEPARTMENTS, 'MC'];

    private static ?array $delivered = null;

    public function percentFor(string $iso): int|float
    {
        $iso = strtoupper($iso);

        return $this->inForce()[$iso]['rate'] ?? (isset(Countries::allNames()[$iso]) ? $this->unlisted() : self::DEFAULT);
    }

    /** The rate of the countries out of the table: the one staff entered, or no VAT for a store of the Union. */
    public function unlisted(): int|float
    {
        return $this->savedUnlisted() ?? (self::sellerInUnion() ? 0 : self::DEFAULT);
    }

    public function savedUnlisted(): int|float|null
    {
        $rate = setting('store_vat_rate_unlisted');

        return is_numeric($rate) ? $rate + 0 : null;
    }

    /** A store without the VAT number of a member state keeps the rates it had: nothing says where it is established. */
    public static function sellerInUnion(): bool
    {
        return VatNumberValidator::memberState(setting('billing_vat_number')) !== null;
    }

    /** The member state of the store, or the French department that its address names: they share the French number, not the rate. */
    public static function sellerCountry(): ?string
    {
        $state = VatNumberValidator::memberState(setting('billing_vat_number'));
        $address = strtoupper((string) setting('billing_country'));

        return $state === 'FR' && in_array($address, self::UNDER_FRENCH_NUMBER, true) ? $address : $state;
    }

    /** The member state whose VAT applies there: the French departments under VAT and Monaco count as France. */
    public static function memberStateFor(string $iso): string
    {
        $iso = strtoupper($iso);

        return in_array($iso, ['GP', 'MC', 'MQ', 'RE'], true) ? 'FR' : $iso;
    }

    /** A French department with its own rate, for a store of the Union. */
    public static function isDepartment(string $iso): bool
    {
        return self::sellerInUnion() && in_array(strtoupper($iso), self::FRENCH_DEPARTMENTS, true);
    }

    /** The same, when the store is not established there. */
    public static function isOtherDepartment(string $iso): bool
    {
        return self::isDepartment($iso) && strtoupper($iso) !== self::sellerCountry();
    }

    /** The delivered table lists the VAT territory of the Union, and the French departments that have their own rates. */
    public static function isOutsideUnion(string $iso): bool
    {
        $iso = strtoupper($iso);

        return isset(Countries::allNames()[$iso]) && ! in_array($iso, array_column(self::delivered(), 'country'), true);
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
