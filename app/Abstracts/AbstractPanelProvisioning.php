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

namespace App\Abstracts;

use App\Contracts\Provisioning\CardAdminServiceInterface;
use App\Contracts\Provisioning\PanelProvisioningInterface;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Models\Provisioning\Service;

abstract class AbstractPanelProvisioning implements PanelProvisioningInterface
{
    protected string $uuid;

    public function render(Service $service, array $permissions = [])
    {
        return 'Empty panel';
    }

    public function renderAdmin(Service $service)
    {
        return 'Empty panel';
    }

    public function permissions(): array
    {
        return [];
    }

    public function uuid(): string
    {
        return $this->uuid;
    }

    public function tabs(Service $service): array
    {
        return [];
    }

    public function cardAdmin(Service $service): ?CardAdminServiceInterface
    {
        return null;
    }

    public function getTab(Service $service, string $uuid): ?ProvisioningTabDTO
    {
        $tabs = $this->tabs($service);
        foreach ($tabs as $tab) {
            if ($tab->uuid === $uuid) {
                return $tab;
            }
        }

        return null;
    }
}
