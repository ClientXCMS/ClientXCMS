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

namespace App\Models\Traits;

use App\Models\Billing\InvoiceItem;

trait HidesSecretData
{
    // Item or service data without its credentials, for anything serialised or displayed.
    public static function withoutSecrets(mixed $data): mixed
    {
        return is_array($data) ? array_filter($data, fn ($key) => ! self::isSecretDataKey((string) $key), ARRAY_FILTER_USE_KEY) : $data;
    }

    public static function onlySecrets(array $data): array
    {
        return array_filter($data, fn ($key) => self::isSecretDataKey((string) $key), ARRAY_FILTER_USE_KEY);
    }

    public static function isSecretDataKey(string $key): bool
    {
        $key = strtolower($key);

        return in_array($key, InvoiceItem::SECRET_DATA_KEYS, true) || str_ends_with($key, 'password') || app('extension')->getSecretDataKeys()->containsStrict($key);
    }

    public function toArray()
    {
        $array = parent::toArray();
        if (isset($array['data'])) {
            $array['data'] = self::withoutSecrets($array['data']);
        }

        return $array;
    }
}
