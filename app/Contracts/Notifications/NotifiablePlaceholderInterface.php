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

namespace App\Contracts\Notifications;

interface NotifiablePlaceholderInterface
{
    public function getFullNameAttribute(): string;

    public function excerptFullName(int $length = 24): string;

    public function getLocale(): string;
}
