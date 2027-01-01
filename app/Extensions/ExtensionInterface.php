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

namespace App\Extensions;

use App\DTO\Core\Extensions\ExtensionDTO;
use Composer\Autoload\ClassLoader;
use Illuminate\Foundation\Application;

interface ExtensionInterface
{
    public function autoload(ExtensionDTO $DTO, Application $application, ClassLoader $composer): void;

    public function getExtensions(bool $enabledOnly = false): array;
}
