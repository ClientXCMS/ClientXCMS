<?php

namespace App\Services\Store;

use Illuminate\Validation\Rule;

/** What the VAT looks at to choose between the country of the customer and the one of the store. */
enum ServiceNature: string
{
    case Online = 'online';
    case Human = 'human';

    /** The key of the product metadata, of the line data and of the forms. */
    public const KEY = 'service_nature';

    /** The nature that someone chose, if any. */
    public static function chosen(mixed $data): ?self
    {
        $value = self::decoded($data)[self::KEY] ?? null;

        return is_string($value) ? self::tryFrom($value) : null;
    }

    public static function of(mixed $data): self
    {
        return self::chosen($data) ?? self::Online;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_map(fn (self $nature) => __('billing.service_nature.'.$nature->value), self::cases()));
    }

    /** @return array<int, mixed> */
    public static function rules(): array
    {
        return ['nullable', 'string', Rule::enum(self::class)];
    }

    public function writeOn(mixed $data): array
    {
        return [self::KEY => $this->value] + self::decoded($data);
    }

    // Some lines were written with their data already encoded.
    private static function decoded(mixed $data): array
    {
        $data = is_string($data) ? json_decode($data, true) : $data;

        return is_array($data) ? $data : [];
    }
}
