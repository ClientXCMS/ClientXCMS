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

use Illuminate\Contracts\Database\Eloquent\Builder;

trait ModelStatutTrait
{
    /**
     * @var array|string[] - Types of status
     *                     Active : visible and can be used for everyone
     *                     Hidden : visible but can't be used for everyone
     *                     Unreferenced : not visible and can be used for admin only
     */
    public array $statusList = [
        'active',
        'hidden',
        'unreferenced',
    ];

    public function isValid(bool $canUnreferenced = false)
    {
        if ($this->status == 'active') {
            return true;
        }
        if ($canUnreferenced && $this->status == 'unreferenced') {
            return true;
        }

        return false;
    }

    public function isNotValid(bool $canUnreferenced = false)
    {
        return ! $this->isValid($canUnreferenced);
    }

    public function switchStatus(string $status)
    {
        $this->status = $status;
        $this->save();
    }

    public static function getAvailable(bool $inAdmin = false): Builder
    {
        if ($inAdmin) {
            return self::query()->whereIn('status', ['active', 'unreferenced'], 'or');
        }

        return self::where('status', 'active', 'or');
    }
}
