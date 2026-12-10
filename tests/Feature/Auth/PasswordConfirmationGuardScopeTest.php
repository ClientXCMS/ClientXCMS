<?php

namespace Tests\Feature\Auth;

use App\Core\Auth\PasswordPolicy;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Services\Core\LocaleService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PasswordConfirmationGuardScopeTest extends TestCase
{
    use RefreshDatabase;

    private bool $prefixSetByTest = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
    }

    protected function tearDown(): void
    {
        if ($this->prefixSetByTest) {
            unset($_SERVER['ADMIN_PREFIX'], $_ENV['ADMIN_PREFIX']);
            putenv('ADMIN_PREFIX');
        }
        parent::tearDown();
    }

    private function staffMember(): Admin
    {
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);
        $admin = Admin::first();
        $role = $admin->role;
        $role->is_admin = true;
        $role->level = 10;
        $role->save();
        $role->permissions()->sync(Permission::whereIn('name', ['admin.manage_api_keys'])->pluck('id'));

        return $admin;
    }

    public function test_customer_password_confirmation_does_not_unlock_admin_routes(): void
    {
        $customer = Customer::factory()->create();
        $admin = $this->staffMember();

        $this->actingAs($customer, 'web');
        $this->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertRedirect(route('front.profile.index'));

        $this->actingAs($admin, 'admin');
        $this->get(route('admin.api-keys.index'))
            ->assertRedirect(route('admin.password.confirm'));
    }

    public function test_admin_password_confirmation_unlocks_admin_routes(): void
    {
        $admin = $this->staffMember();

        $this->actingAs($admin, 'admin');
        $this->post(route('admin.password.confirm'), ['password' => 'password'])
            ->assertRedirect();

        $this->get(route('admin.api-keys.index'))->assertOk();
    }

    public function test_admin_password_confirmation_does_not_unlock_customer_passkey_management(): void
    {
        Setting::updateSettings('passkeys_enabled', 'true');
        $customer = Customer::factory()->create();
        $admin = $this->staffMember();

        $this->actingAs($admin, 'admin');
        $this->post(route('admin.password.confirm'), ['password' => 'password'])
            ->assertRedirect();

        $this->actingAs($customer, 'web');
        $this->get(route('front.profile.passkeys.options'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_admin_confirmation_expires_with_the_configured_timeout(): void
    {
        config(['auth.password_timeout' => 60]);
        $admin = $this->staffMember();

        $this->actingAs($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time() - 61])
            ->get(route('admin.api-keys.index'))
            ->assertRedirect(route('admin.password.confirm'));
    }

    public function test_security_settings_ask_for_the_password_again(): void
    {
        $admin = $this->staffMember();

        $this->actingAs($admin, 'admin')
            ->put(route('admin.settings.security.security'), $this->securityPayload(3600))
            ->assertRedirect(route('admin.password.confirm'));

        $this->assertNull($this->storedTimeout());
    }

    public function test_a_confirmed_administrator_saves_the_confirmation_window(): void
    {
        $admin = $this->staffMember();

        $this->actingAs($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->put(route('admin.settings.security.security'), $this->securityPayload(3600))
            ->assertSessionHasNoErrors();

        $this->assertSame('3600', $this->storedTimeout());
    }

    public function test_the_confirmation_window_cannot_be_set_beyond_a_day(): void
    {
        $admin = $this->staffMember();

        $this->actingAs($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->put(route('admin.settings.security.security'), $this->securityPayload(2000000000))
            ->assertSessionHasErrors('password_timeout');

        $this->assertNull($this->storedTimeout());
    }

    public function test_a_stored_confirmation_window_beyond_a_day_still_expires_after_a_day(): void
    {
        config(['auth.password_timeout' => 2000000000]);
        $admin = $this->staffMember();

        $this->actingAs($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time() - 2 * 86400])
            ->get(route('admin.api-keys.index'))
            ->assertRedirect(route('admin.password.confirm'));
    }

    private function securityPayload(int $passwordTimeout): array
    {
        // Same ADMIN_PREFIX as env() reads, so saving never rewrites the environment file.
        $prefix = (string) env('ADMIN_PREFIX', '');
        if ($prefix === '') {
            $prefix = 'admin';
            $this->prefixSetByTest = true;
            $_SERVER['ADMIN_PREFIX'] = $_ENV['ADMIN_PREFIX'] = $prefix;
            putenv('ADMIN_PREFIX='.$prefix);
        }

        return [
            'hash_driver' => config('hashing.driver'),
            PasswordPolicy::SETTING => PasswordPolicy::STANDARD,
            'captcha_driver' => 'none',
            'admin_prefix' => $prefix,
            'mfa_sms_driver' => 'log',
            'force_2fa_admin' => 'false',
            'password_timeout' => $passwordTimeout,
        ];
    }

    private function storedTimeout(): ?string
    {
        return DB::table('settings')->where('name', 'password_timeout')->value('value');
    }
}
