<?php

namespace Tests\Feature\Admin\Core;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProfileTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_factor_options_require_a_recent_password_confirmation(): void
    {
        $admin = Admin::factory()->create();
        $admin->setTwoFactorEmailOnNewIp(true);

        $this->actingAs($admin, 'admin')->withSession(['2fa_verified_admin' => $admin->id])
            ->post(route('admin.profile.2fa_options'))
            ->assertRedirect(route('admin.password.confirm'));

        $this->assertTrue($admin->fresh()->twoFactorEmailOnNewIpEnabled());
        $this->assertEmpty($admin->fresh()->twoFactorTrustedIps());
    }

    public function test_two_factor_options_are_saved_after_a_password_confirmation(): void
    {
        $admin = Admin::factory()->create();

        $this->actingAs($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->post(route('admin.profile.2fa_options'), ['2fa_email_new_ip' => 'on'])
            ->assertRedirect();

        $this->assertEmpty($admin->fresh()->twoFactorTrustedIps());
        $this->assertTrue($admin->fresh()->twoFactorEmailOnNewIpEnabled());
    }

    public function test_recovery_codes_require_a_recent_password_confirmation(): void
    {
        $admin = Admin::factory()->create();
        $admin->twoFactorEnable('SOMESECRET2FAKEY');

        $this->actingAs($admin, 'admin')->withSession(['2fa_verified_admin' => $admin->id])
            ->get(route('admin.profile.2fa_codes'))
            ->assertRedirect(route('admin.password.confirm'));
    }

    public function test_recovery_codes_are_downloaded_after_a_password_confirmation(): void
    {
        $admin = Admin::factory()->create();
        $admin->twoFactorEnable('SOMESECRET2FAKEY');
        $code = $admin->twoFactorRecoveryCodes()[0];

        $response = $this->actingAs($admin, 'admin')
            ->withSession(['2fa_verified_admin' => $admin->id, RequireAdminPassword::SESSION_KEY => time()])
            ->get(route('admin.profile.2fa_codes'));

        $response->assertOk();
        $this->assertStringContainsString($code, $response->streamedContent());
    }
}
