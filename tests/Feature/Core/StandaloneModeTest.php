<?php

namespace Tests\Feature\Core;

use App\Core\Environment\RuntimeEnvironment;
use App\Core\License\ExtensionEntitlements;
use App\Core\License\LicenseGateway;
use App\DTO\Core\Extensions\ExtensionDTO;
use App\Exceptions\AccountLinkRequiredException;
use App\Exceptions\LicenseInvalidException;
use App\Http\Middleware\InstallationMiddleware;
use App\Http\Middleware\LicenseMiddleware;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class StandaloneModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_install_continues_to_registration_without_oauth_once_settings_are_saved(): void
    {
        Admin::query()->forceDelete();
        $middleware = new InstallationMiddleware;
        $this->assertSame('install/settings', $middleware->step());

        Setting::updateSettings(['app_install_settings_done' => 'true']);

        $this->assertSame('install/register', $middleware->step());
    }

    public function test_install_is_not_linked_without_refresh_token(): void
    {
        $this->assertFalse(app('license')->isLinked());

        Setting::updateSettings(['app_license_refresh_token' => 'token'], null, false);

        $this->assertTrue(app('license')->isLinked());
    }

    public function test_oauth_client_saved_in_settings_is_used_without_env(): void
    {
        $this->assertFalse(app('license')->hasOAuthClient());

        RuntimeEnvironment::put(['OAUTH_CLIENT_ID' => '42', 'OAUTH_CLIENT_SECRET' => 'secret']);

        $this->assertTrue(app('license')->hasOAuthClient());
        $this->assertStringContainsString('client_id=42', app('license')->getAuthorizationUrl());
        $this->assertNotSame('secret', Setting::where('name', 'env_oauth_client_secret')->value('value'));
    }

    public function test_license_middleware_never_blocks_when_unlinked(): void
    {
        $response = (new LicenseMiddleware)->handle(Request::create('/admin'), fn () => response('passed'));

        $this->assertSame('passed', $response->getContent());
        $this->assertFalse(Cache::has(LicenseMiddleware::ERROR_CACHE_KEY));
    }

    public function test_license_failure_is_reported_and_backed_off_instead_of_blocking(): void
    {
        $gateway = $this->mock(LicenseGateway::class);
        $gateway->shouldReceive('isLinked')->andReturn(true);
        $gateway->shouldReceive('getLicense')->once()->andThrow(new LicenseInvalidException('License expired'));
        $this->app->instance('license', $gateway);
        $middleware = new LicenseMiddleware;

        $first = $middleware->handle(Request::create('/admin'), fn () => response('passed'));
        $second = $middleware->handle(Request::create('/admin'), fn () => response('passed'));

        $this->assertSame('passed', $first->getContent());
        $this->assertSame('passed', $second->getContent(), 'The second request is served from the backoff without calling the server');
        $this->assertSame('License expired', Cache::get(LicenseMiddleware::ERROR_CACHE_KEY));
    }

    public function test_dashboard_shows_the_license_failure(): void
    {
        Cache::put(LicenseMiddleware::ERROR_CACHE_KEY, 'License expired', now()->addHour());

        $this->performAdminAction('get', route('admin.dashboard'))
            ->assertOk()
            ->assertSee('License expired');
    }

    public function test_paid_extension_stays_activable_once_granted(): void
    {
        $paid = new ExtensionDTO('paid-addon', 'addon', true, ['price' => 29]);
        $this->assertFalse($paid->isActivable());

        ExtensionEntitlements::remember(['paid-addon']);

        $this->assertTrue($paid->isActivable());
        $this->assertTrue((new ExtensionDTO('free-addon', 'addon', true, ['price' => 0]))->isActivable());
    }

    public function test_entitlements_are_merged_not_replaced(): void
    {
        ExtensionEntitlements::remember(['a']);
        ExtensionEntitlements::remember(['b']);

        $this->assertSame(['a', 'b'], ExtensionEntitlements::all());
    }

    public function test_marketplace_download_requires_a_linked_account(): void
    {
        $this->expectException(AccountLinkRequiredException::class);

        app('license')->download('some-addon', fopen('php://memory', 'w+b'));
    }

    public function test_unlinked_license_page_offers_to_link_the_account(): void
    {
        $admin = $this->staff([Permission::MANAGE_LICENSE]);

        $this->be($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->get(route('admin.license.index'))
            ->assertOk()
            ->assertSee(__('admin.license.unlinked_title'))
            ->assertSee(route('admin.license.link'));
    }

    public function test_a_refused_license_link_asks_for_the_client_secret_again(): void
    {
        $this->be($this->staff([Permission::MANAGE_LICENSE]), 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->from(route('admin.license.index'))
            ->post(route('admin.license.link'), ['client_id' => 'typed-client', 'client_secret' => 'typed-secret'])
            ->assertRedirect(route('admin.license.index'))->assertSessionHasErrors('client_id');
        $this->assertArrayNotHasKey('client_secret', session()->getOldInput());

        $this->get(route('admin.license.index'))->assertOk()
            ->assertSee('name="client_secret"', false)->assertSee('typed-client')->assertDontSee('typed-secret');
    }

    public function test_unlink_forgets_the_refresh_token(): void
    {
        Setting::updateSettings(['app_license_refresh_token' => 'token'], null, false);
        $admin = $this->staff([Permission::MANAGE_LICENSE]);

        $this->be($admin, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => time()])
            ->post(route('admin.license.unlink'))
            ->assertRedirect(route('admin.license.index'));

        $this->assertFalse(app('license')->isLinked());
        $this->assertDatabaseMissing('settings', ['name' => 'app_license_refresh_token']);
    }

    public function test_catalog_outage_is_reported(): void
    {
        $this->assertTrue(app('extension')->isCatalogAvailable());

        Cache::put('extensions_catalog_unavailable', true, now()->addMinutes(10));

        $this->assertFalse(app('extension')->isCatalogAvailable());
    }

    private function staff(array $permissions): Admin
    {
        Setting::updateSettings(['password_timeout' => '999999']);

        return $this->createAdminWithPermissions($permissions);
    }
}
