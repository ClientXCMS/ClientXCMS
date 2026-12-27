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

namespace App\Casts;

use App\Models\Billing\InvoiceItem;
use App\Services\Domain\StoredTransferCodes;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Casts\Json;

/**
 * An array column whose domain transfer code is stored encrypted and read in clear.
 */
class TransferCodeDataCast implements CastsAttributes, ComparesCastableAttributes
{
    public function get($model, string $key, $value, array $attributes)
    {
        return $value === null ? null : InvoiceItem::revealData(Json::decode($value));
    }

    public function set($model, string $key, $value, array $attributes)
    {
        if (is_array($value) && (filled($value['auth_code'] ?? null) || isset($value['auth_code_encrypted']))) {
            $value = InvoiceItem::protectData($value);
        }

        return [$key => $value === null ? null : Json::encode($value)];
    }

    // The same code encrypts differently each time: the readable data is compared, and a code still in clear counts as a change.
    public function compare($model, string $key, $firstValue, $secondValue)
    {
        return StoredTransferCodes::isClear($firstValue) === StoredTransferCodes::isClear($secondValue)
            && $this->get($model, $key, $firstValue, []) === $this->get($model, $key, $secondValue, []);
    }
}
