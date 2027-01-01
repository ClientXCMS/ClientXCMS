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

use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Models\Provisioning\Service;

interface PanelProvisioningInterface
{
    public function uuid(): string;

    /**
     * @return array<ProvisioningTabDTO>
     */
    public function tabs(Service $service): array;

    public function render(Service $service, array $permissions = []);

    public function renderAdmin(Service $service);

    public function permissions(): array;

    public function cardAdmin(Service $service): ?CardAdminServiceInterface;

    public function getTab(Service $service, string $uuid): ?ProvisioningTabDTO;
}
