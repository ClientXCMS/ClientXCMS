<?php

namespace Tests\Fixtures;

use App\Abstracts\AbstractPanelProvisioning;
use App\Contracts\Provisioning\PanelProvisioningInterface;
use App\Core\NoneProductType;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Models\Provisioning\Service;

/**
 * Product type of a module whose panel declares the permissions a customer can delegate, and tabs.
 */
class DelegablePanelProductType extends NoneProductType
{
    public function __construct(protected string $uuid, private \Closure $permissions, private array $tabs = []) {}

    public function panel(): ?PanelProvisioningInterface
    {
        return new class($this->permissions, $this->tabs) extends AbstractPanelProvisioning
        {
            protected string $uuid = 'delegable';

            public function __construct(private \Closure $permissions, private array $tabs) {}

            public function permissions(): array
            {
                return ($this->permissions)();
            }

            public function tabs(Service $service): array
            {
                return array_map(fn (array $tab) => new ProvisioningTabDTO($tab + ['active' => true, 'title' => 'Tab '.$tab['uuid'], 'icon' => '']), $this->tabs);
            }

            public function render(Service $service, array $permissions = [])
            {
                return 'Content of the panel';
            }

            public function renderConsole(Service $service)
            {
                return 'Content of the console';
            }

            public function renderNotes(Service $service)
            {
                return 'Content of the notes';
            }

            public function renderFiles(Service $service)
            {
                return 'Content of the files';
            }

            public function renderBilling(Service $service)
            {
                return 'Content of the billing';
            }

            public function renderStaff(Service $service)
            {
                return 'Content for the staff';
            }
        };
    }
}
