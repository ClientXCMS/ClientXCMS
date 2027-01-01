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

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

trait BoundsApiPageSize
{
    protected const MAX_PAGE_SIZE = 100;

    protected function boundedPageSize(Request $request, int $default): int
    {
        $perPage = filter_var($request->input('per_page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return min($perPage === false ? $default : $perPage, self::MAX_PAGE_SIZE);
    }
}
