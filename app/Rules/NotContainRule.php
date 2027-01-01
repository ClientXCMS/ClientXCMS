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

class NotContainRule implements ValidationRule
{
    private array $strings = [];

    public function __construct(array $strings = [])
    {
        $this->strings = $strings;
    }

    /**
     * Run the validation rule.
     *
     * @param  \Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        foreach ($this->strings as $string) {
            if (str_contains($value, $string)) {
                $fail("The :attribute field must not contain the value: {$string}.");

                return;
            }
        }
    }
}
