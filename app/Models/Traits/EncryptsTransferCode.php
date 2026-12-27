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
