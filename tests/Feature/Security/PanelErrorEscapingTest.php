<?php

namespace Tests\Feature\Security;

use App\Contracts\Provisioning\PanelProvisioningInterface;
use App\Core\NoneProductType;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Models\Provisioning\Service;
use Mockery\MockInterface;
use Tests\TestCase;

class PanelErrorEscapingTest extends TestCase
{
    public function test_the_error_of_a_panel_is_text_in_debug_mode_and_a_general_message_otherwise(): void
    {
        config(['app.debug' => true]);
        $panel = \Mockery::mock(PanelProvisioningInterface::class, fn (MockInterface $mock) => $mock->shouldReceive('tabs')->andThrow(new \Exception('Panel said <img src=x onerror=alert(1)>')));
        $type = \Mockery::mock(NoneProductType::class, fn (MockInterface $mock) => $mock->shouldReceive('panel')->andReturn($panel));
        $service = \Mockery::mock(Service::class, fn (MockInterface $mock) => $mock->shouldReceive('productType')->andReturn($type));
        $service->shouldReceive('isActivated')->andReturn(true);

        foreach ([ProvisioningTabDTO::renderPanel($service, true), (new ProvisioningTabDTO)->renderTab($service, true)] as $html) {
            $this->assertSame('Panel said &lt;img src=x onerror=alert(1)&gt;', $html);
        }
        $this->assertSame(__('client.alerts.internalerror'), ProvisioningTabDTO::renderPanel($service));

        config(['app.debug' => false]);
        $this->assertSame(e(__('global.unexpected_error')), ProvisioningTabDTO::renderPanel($service, true));
    }
}
