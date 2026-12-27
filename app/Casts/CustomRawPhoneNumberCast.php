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

use Propaganistas\LaravelPhone\Casts\RawPhoneNumberCast;

class CustomRawPhoneNumberCast extends RawPhoneNumberCast
{
    public function get($model, string $key, $value, array $attributes)
    {
        try {
            return parent::get($model, $key, $value, $attributes);
        } catch (\InvalidArgumentException|\Error $e) {
            return $value;
        }
    }

    public function serialize($model, string $key, $value, array $attributes)
    {
        if (! $value || ! $value instanceof \Propaganistas\LaravelPhone\PhoneNumber) {
            return null;
        }

        return $value->getRawNumber();
    }
}
