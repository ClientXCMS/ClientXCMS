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

class AdminCardWidget
{
    public string $uuid;

    public $render;

    public int $cols;

    public ?string $after;

    public string $permission;

    public function __construct(string $uuid, callable $render, string $permission, int $cols = 1, ?string $after = null)
    {
        $this->uuid = $uuid;
        $this->render = $render;
        $this->cols = $cols;
        $this->after = $after;
        $this->permission = $permission;
    }

    public function render()
    {
        return call_user_func($this->render);
    }
}
