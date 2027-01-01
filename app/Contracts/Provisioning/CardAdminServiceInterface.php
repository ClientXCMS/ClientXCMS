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

namespace App\Contracts\Provisioning;

use App\Models\Provisioning\Service;

interface CardAdminServiceInterface
{
    public function renderAdmin(Service $service);

    public function validate(): array;

    public function update(Service $service, array $data = []);
}
