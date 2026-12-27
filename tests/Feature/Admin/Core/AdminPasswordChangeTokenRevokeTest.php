<?php

namespace Tests\Feature\Admin\Core;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use App\Services\Core\LocaleService;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AdminPasswordChangeTokenRevokeTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'Changed-Passw0rd-2026!';

    private function staff(): Admin
    {
        $role = Role::create(['name' => 'Support', 'level' => 10, 'is_admin' => false]);
        $staff = Admin::factory()->create(['role_id' => $role->id, 'password' => Hash::make('password'), 'remember_token' => 'old-remember-token']);
        $staff->createToken('api-key', ['*']);
        $staff->trustTwoFactorIp('192.0.2.10');

        return $staff;
    }

    private function updateStaff(Admin $staff, array $overrides = [])
    {
        $this->seed(AdminSeeder::class);
        $admin = Admin::first();
        $admin->role->update(['is_admin' => true, 'level' => 100]);

        return $this->actingAs($admin, 'admin')->withSession(['2fa_verified_admin' => $admin->id, RequireAdminPassword::SESSION_KEY => time()])
            ->put(route('admin.staffs.update', $staff), array_merge([
                'id' => $staff->id, 'firstname' => 'First', 'lastname' => 'Last', 'email' => $staff->email,
                'username' => 'user'.$staff->id, 'role_id' => $staff->role_id,
                'locale' => array_key_first(LocaleService::getLocalesNames()),
            ], $overrides));
    }

    private function assertAccessRevoked(Admin $staff): void
    {
        $fresh = $staff->fresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertSame([], $fresh->twoFactorTrustedIps());
        $this->assertNotSame('old-remember-token', $fresh->remember_token);
    }

    public function test_own_password_change_revokes_api_keys_trusted_devices_and_remember_token(): void
    {
        $staff = $this->staff();

        $this->actingAs($staff, 'admin')->withSession(['2fa_verified_admin' => $staff->id])->put(route('admin.profile.password'), [
            'current_password' => 'password', 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertRedirect();

        $this->assertAccessRevoked($staff);
    }

    public function test_password_reset_revokes_api_keys_trusted_devices_and_remember_token(): void
    {
        $staff = $this->staff();
        $resetToken = Password::broker('admins')->createToken($staff);

        $this->post(route('admin.password.store'), [
            'token' => $resetToken, 'email' => $staff->email, 'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertRedirect(route('admin.login'));

        $this->assertAccessRevoked($staff);
    }

    public function test_password_set_by_an_admin_revokes_the_staff_api_keys_and_trusted_devices(): void
    {
        $staff = $this->staff();

        $this->updateStaff($staff, ['password' => self::NEW_PASSWORD])->assertRedirect();

        $this->assertAccessRevoked($staff);
    }

    public function test_staff_update_without_password_keeps_api_keys_and_trusted_devices(): void
    {
        $staff = $this->staff();

        $this->updateStaff($staff)->assertRedirect();

        $fresh = $staff->fresh();
        $this->assertSame('First', $fresh->firstname);
        $this->assertSame(1, $fresh->tokens()->count());
        $this->assertCount(1, $fresh->twoFactorTrustedIps());
    }

    public function test_password_set_by_the_update_admin_command_revokes_the_staff_api_keys_and_trusted_devices(): void
    {
        $staff = $this->staff();

        $this->artisan('clientxcms:update-admin', [
            'id' => $staff->id, '--firstname' => 'First', '--lastname' => 'Last',
            '--email' => $staff->email, '--password' => self::NEW_PASSWORD,
        ])->assertExitCode(0);

        $this->assertAccessRevoked($staff);
    }
}
