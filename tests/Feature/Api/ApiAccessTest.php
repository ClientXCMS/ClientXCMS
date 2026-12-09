<?php

namespace Tests\Feature\Api;

use App\DTO\Core\Extensions\ExtensionDTO;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Setting;
use App\Services\Core\ApiAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_application_scope_answers_404_before_session_starts(): void
    {
        $this->disable(ApiAccessService::SCOPE_APPLICATION);
        $token = Admin::factory()->create()->createToken('full', ['*'])->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/application/servers');

        $response->assertNotFound();
        $this->assertEmpty($response->headers->getCookies(), 'No middleware after the gate should run, including StartSession');
    }

    public function test_scopes_are_toggled_independently(): void
    {
        $this->disable(ApiAccessService::SCOPE_CLIENT);
        $token = Admin::factory()->create()->createToken('full', ['*'])->plainTextToken;

        $this->postJson('/api/client/auth/login', ['email' => 'a@b.c', 'password' => 'x'])->assertNotFound();
        $this->withToken($token)->getJson('/api/application/servers')->assertOk();
    }

    public function test_enabled_scope_reaches_the_endpoint(): void
    {
        $token = Admin::factory()->create()->createToken('full', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/application/servers')->assertOk();
    }

    public function test_disabled_scopes_answer_404_whatever_the_path_encoding(): void
    {
        $this->disable(ApiAccessService::SCOPE_APPLICATION);
        $this->disable(ApiAccessService::SCOPE_CLIENT);
        $token = Admin::factory()->create()->createToken('full', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/%61pplication/servers')->assertNotFound();
        $this->postJson('/api/%63lient/auth/login', ['email' => 'a@b.c', 'password' => 'x'])->assertNotFound();
    }

    public function test_enabled_scope_serves_a_percent_encoded_path(): void
    {
        $token = Admin::factory()->create()->createToken('full', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/%61pplication/servers')->assertOk();
    }

    public function test_scope_is_resolved_from_the_path_prefix_only(): void
    {
        $access = new ApiAccessService;

        $this->assertSame('application', $access->scopeForPath('api/application/discordlink/check'));
        $this->assertSame('client', $access->scopeForPath('/api/client'));
        $this->assertNull($access->scopeForPath('api/applications'));
        $this->assertNull($access->scopeForPath('api/documentation'));
        $this->assertNull($access->scopeForPath('client/services'));
    }

    public function test_api_is_disabled_by_default_without_settings(): void
    {
        setting()->set(['api_application_enabled' => null, 'api_client_enabled' => null]);

        $this->assertFalse((new ApiAccessService)->isEnabled('application'));
        $this->assertFalse((new ApiAccessService)->isEnabled('client'));
        $this->assertFalse((new ApiAccessService)->isEnabled('unknown'));
    }

    public function test_admin_can_enable_a_scope_from_api_keys_page(): void
    {
        $this->disable(ApiAccessService::SCOPE_CLIENT);
        $admin = $this->staff(['admin.manage_api_keys']);

        $this->be($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->post(route('admin.api-keys.access'), ['scope' => 'client', 'enabled' => 1])
            ->assertRedirect(route('admin.api-keys.index'));

        $this->assertDatabaseHas('settings', ['name' => 'api_client_enabled', 'value' => 'true']);
        $this->assertTrue((new ApiAccessService)->isEnabled('client'));
    }

    public function test_toggle_requires_permission_and_a_known_scope(): void
    {
        $admin = $this->staff(['admin.show_invoices']);
        $this->be($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->post(route('admin.api-keys.access'), ['scope' => 'client', 'enabled' => 1])
            ->assertForbidden();

        $admin = $this->staff(['admin.manage_api_keys']);
        $this->be($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->post(route('admin.api-keys.access'), ['scope' => 'everything', 'enabled' => 1])
            ->assertSessionHasErrors('scope');
    }

    public function test_api_keys_page_shows_the_access_toggles(): void
    {
        $admin = $this->staff(['admin.manage_api_keys']);

        $this->be($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->get(route('admin.api-keys.index'))
            ->assertOk()
            ->assertSee(__('admin.api_keys.access.title'));
    }

    public function test_extension_requirements_are_read_from_composer_json(): void
    {
        $dir = sys_get_temp_dir().'/ctx-api-ext-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/composer.json', json_encode(['requires_api' => ['application', 'bogus']]));
        $extension = new class('discordlink', 'addon', true) extends ExtensionDTO
        {
            public string $path = '';

            public function extensionPath(): string
            {
                return $this->path;
            }
        };
        $extension->path = $dir;

        try {
            $this->assertSame(['application'], (new ApiAccessService)->requiredScopes($extension));
        } finally {
            @unlink($dir.'/composer.json');
            @rmdir($dir);
        }
    }

    public function test_upgrade_migration_keeps_the_scopes_existing_tokens_use(): void
    {
        $migration = require database_path('migrations/2026_11_28_000001_enable_api_scopes_in_use.php');
        \Illuminate\Support\Facades\DB::table('settings')->whereIn('name', ['api_application_enabled', 'api_client_enabled'])->delete();
        Admin::factory()->create()->createToken('discordlink', ['discordlink:*']);
        \App\Models\Account\Customer::factory()->create()->createToken('2fa-pending', ['client-api']);
        Setting::create(['name' => 'helpdesk_inbound_webhook_token', 'value' => 'old']);

        $migration->up();

        $this->assertDatabaseHas('settings', ['name' => 'api_application_enabled', 'value' => 'true']);
        // A pending 2FA token alone does not mean the client API is in use.
        $this->assertDatabaseHas('settings', ['name' => 'api_client_enabled', 'value' => 'false']);
        $this->assertDatabaseMissing('settings', ['name' => 'helpdesk_inbound_webhook_token']);
    }

    private function disable(string $scope): void
    {
        setting()->set(ApiAccessService::settingName($scope), false);
    }

    private function staff(array $permissions): Admin
    {
        Setting::updateSettings(['password_timeout' => '999999']);

        return $this->createAdminWithPermissions($permissions);
    }
}
