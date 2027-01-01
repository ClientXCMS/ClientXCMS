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

namespace App\DTO\Admin\Settings;

use Illuminate\Support\Collection;

class SettingsCardDTO
{
    public string $uuid;

    public string $name;

    public string $description;

    public Collection $items;

    public int $order;

    public bool $is_active;

    public int $columns;

    public string $icon;

    public function __construct(string $uuid, string $name, string $description, int $order, Collection $items, bool $is_active = true, int $columns = 2, string $icon = 'bi bi-gear')
    {
        $this->uuid = $uuid;
        $this->name = $name;
        $this->description = $description;
        $this->items = $items;
        $this->order = $order;
        $this->is_active = $is_active;
        $this->columns = $columns;
        $this->icon = $icon;
    }
}
