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

use App\Services\Domain\StoredTransferCodes;

/**
 * Goes with TransferCodeDataCast on the data column: a code saved in clear by an earlier version is encrypted when its row is read.
 */
trait EncryptsTransferCode
{
    protected static function bootEncryptsTransferCode(): void
    {
        static::retrieved(function (self $model) {
            $raw = $model->attributes['data'] ?? null;
            if (! StoredTransferCodes::isClear($raw) || $model->getKey() === null) {
                return;
            }
            $stored = app(StoredTransferCodes::class)->encrypt($model->getTable(), $model->getKey(), $raw);
            if ($stored !== null) {
                $model->attributes['data'] = $stored;
                $model->syncOriginalAttribute('data');
            }
        });
    }
}
