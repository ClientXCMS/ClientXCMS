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

namespace App\DTO\Core\Extensions;

class ExtensionInstallDTO
{
    public bool $isInstalled;

    public string $name;

    public string $version;

    public bool $isUpdated;

    public bool $isActivated;

    public function __construct(bool $isInstalled, string $name, string $version, bool $isUpdated, bool $isActivated)
    {
        $this->isInstalled = $isInstalled;
        $this->name = $name;
        $this->version = $version;
        $this->isUpdated = $isUpdated;
        $this->isActivated = $isActivated;
    }
}
