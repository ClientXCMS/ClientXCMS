<?php

namespace Tests\Fixtures;

use App\Abstracts\AbstractPanelProvisioning;
use App\Contracts\Provisioning\PanelProvisioningInterface;
use App\Core\NoneProductType;

/**
 * Product type of a module whose panel declares the permissions a customer can delegate.
 */
class DelegablePanelProductType extends NoneProductType
{
    public function __construct(protected string $uuid, private \Closure $permissions) {}

    public function panel(): ?PanelProvisioningInterface
    {
        return new class($this->permissions) extends AbstractPanelProvisioning
        {
            protected string $uuid = 'delegable';

            public function __construct(private \Closure $permissions) {}

            public function permissions(): array
            {
                return ($this->permissions)();
            }
        };
    }
}
