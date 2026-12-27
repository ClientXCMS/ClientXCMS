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

namespace App\DTO\Admin\Dashboard\Earn;

class EarnStatisticsItemDTO
{
    public string $icon;

    public string $title;

    public string $value;

    public string $description;

    public string $color;

    public function __construct(string $icon, string $title, string $value, string $color)
    {
        $this->icon = $icon;
        $this->title = $title;
        $this->value = $value;
        $this->color = $color;
    }
}
