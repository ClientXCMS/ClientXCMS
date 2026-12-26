<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TrustedDeviceLifetimeNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Setting::updateSettings(['force_2fa_client' => 'true', 'force_2fa_admin' => 'true']);
    }

    public function test_the_site_announces_the_default_lifetime_of_a_trusted_device(): void
    {
        $this->actingAs(Customer::factory()->create(), 'web')->get(route('auth.2fa'))
            ->assertOk()->assertSee(__('client.profile.2fa.trust_device', ['days' => 7]));
    }

    public function test_the_site_announces_the_configured_lifetime_of_a_trusted_device(): void
    {
        Setting::updateSettings(['trust_device_days' => '12']);

        $this->actingAs(Customer::factory()->create(), 'web')->get(route('auth.2fa'))
            ->assertOk()->assertSee(__('client.profile.2fa.trust_device', ['days' => 12]));
    }

    public function test_the_administration_announces_the_default_lifetime_of_a_trusted_device(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.auth.2fa'))
            ->assertOk()->assertSee(__('client.profile.2fa.trust_device', ['days' => 7]));
    }

    public function test_the_administration_announces_the_configured_lifetime_of_a_trusted_device(): void
    {
        Setting::updateSettings(['trust_device_days' => '12']);

        $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.auth.2fa'))
            ->assertOk()->assertSee(__('client.profile.2fa.trust_device', ['days' => 12]));
    }
}
