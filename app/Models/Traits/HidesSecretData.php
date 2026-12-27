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

use App\Models\Billing\InvoiceItem;
use Illuminate\Support\Arr;

trait HidesSecretData
{
    // Item or service data without its credentials, for anything serialised or displayed.
    public static function withoutSecrets(mixed $data): mixed
    {
        return is_array($data) ? Arr::except($data, InvoiceItem::SECRET_DATA_KEYS) : $data;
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
