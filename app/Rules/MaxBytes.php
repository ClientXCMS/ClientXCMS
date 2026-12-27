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

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The "max" rule counts characters, a text column counts bytes.
 */
class MaxBytes implements ValidationRule
{
    public const TEXT_COLUMN = 65535;

    public function __construct(private readonly int $max = self::TEXT_COLUMN) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > $this->max) {
            $fail('validation.max_bytes')->translate(['max' => $this->max]);
        }
    }
}
