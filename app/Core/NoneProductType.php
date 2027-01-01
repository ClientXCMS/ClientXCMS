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

namespace App\Core;

use App\Abstracts\AbstractProductType;

class NoneProductType extends AbstractProductType
{
    protected string $uuid = 'none';

    protected string $title = 'None';

    protected string $type = 'service';

    public function server(): ?\App\Contracts\Provisioning\ServerTypeInterface
    {
        return new NoneServerType;
    }
}
