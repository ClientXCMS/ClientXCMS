<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TrustDeviceCheckboxBorderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Setting::updateSettings(['force_2fa_client' => 'true', 'force_2fa_admin' => 'true']);
    }

    public function test_the_site_trust_device_box_has_the_admin_checkbox_border(): void
    {
        $page = $this->actingAs(Customer::factory()->create(), 'web')->get(route('auth.2fa'))->assertOk()->getContent();

        $this->assertSame(['border-gray-500', 'dark:border-gray-400'], $this->borders($page));
    }

    public function test_the_administration_trust_device_box_has_the_admin_checkbox_border(): void
    {
        $page = $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.auth.2fa'))->assertOk()->getContent();

        $this->assertSame(['border-gray-500', 'dark:border-gray-400'], $this->borders($page));
    }

    private function borders(string $page): array
    {
        preg_match('/<input[^>]*name="trust_device"[^>]*class="([^"]*)"/', $page, $match);
        $classes = explode(' ', $match[1] ?? '');

        return array_values(array_filter($classes, fn (string $class) => preg_match('/^(dark:)?border-gray-\d+$/', $class) === 1));
    }
}
