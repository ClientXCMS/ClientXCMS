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

namespace App\Services\Domain;

use App\Models\Billing\InvoiceItem;
use Illuminate\Support\Facades\DB;

class StoredTransferCodes
{
    public static function isClear(?string $raw): bool
    {
        if ($raw === null || ! str_contains($raw, '"auth_code"')) {
            return false;
        }
        $code = json_decode($raw, true)['auth_code'] ?? null;

        return is_string($code) && $code !== '';
    }

    public static function isEncrypted(?string $raw): bool
    {
        return $raw !== null && str_contains($raw, '"auth_code_encrypted"');
    }

    /**
     * Encrypt the code of one row, only if the row still holds the data that was read.
     *
     * @return string|null the data now stored, null when nothing was written
     */
    public function encrypt(string $table, int $id, string $raw): ?string
    {
        if (! self::isClear($raw)) {
            return null;
        }

        return DB::transaction(function () use ($table, $id, $raw) {
            if (DB::table($table)->where('id', $id)->lockForUpdate()->value('data') !== $raw) {
                return null;
            }
            $data = json_encode(InvoiceItem::protectData(json_decode($raw, true)));
            DB::table($table)->where('id', $id)->update(['data' => $data]);

            return $data;
        });
    }
}
