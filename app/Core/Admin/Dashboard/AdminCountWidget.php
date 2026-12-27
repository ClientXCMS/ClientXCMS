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

namespace App\Core\Admin\Dashboard;

class AdminCountWidget
{
    public string $uuid;

    public string $title;

    public $value;

    public string $icon;

    public string $permission;

    public bool $small;

    public ?string $url;

    public function __construct(string $uuid, string $icon, string $title, $value, string $permission, bool $small = false, ?string $url = null)
    {
        $this->uuid = $uuid;
        $this->title = $title;
        $this->value = $value;
        $this->icon = $icon;
        $this->permission = $permission;
        $this->small = $small;
        $this->url = $url;
    }

    public function value()
    {
        if (is_callable($this->value)) {
            return call_user_func($this->value);
        }

        return $this->value;
    }
}
