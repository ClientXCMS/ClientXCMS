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
