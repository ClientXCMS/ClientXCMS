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
 * Year: 2026
 */

namespace App\Core\License;

use App\Models\Admin\Setting;

/**
 * Paid extensions the license has granted at least once. Kept locally so an
 * extension already bought keeps working when the account is unlinked or the
 * license server is unreachable; only its updates need the link.
 */
class ExtensionEntitlements
{
    private const SETTING = 'extensions_entitled';

    /**
     * @param  array<int, string>  $uuids
     */
    public static function remember(array $uuids): void
    {
        $merged = array_values(array_unique(array_merge(self::all(), array_map('strval', $uuids))));
        sort($merged);
        if ($merged === self::all()) {
            return;
        }
        Setting::updateSettings([self::SETTING => json_encode($merged)], null, false);
    }

    public static function has(string $uuid): bool
    {
        return in_array($uuid, self::all(), true);
    }

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        try {
            $decoded = json_decode((string) setting(self::SETTING, '[]'), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
