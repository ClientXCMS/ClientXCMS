<?php

namespace Tests\Feature\Admin\Settings;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Services\Core\LocaleService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SettingsPasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    /** Forms that hold neither a secret nor an address that visitors are led to. */
    private const WITHOUT_CONFIRMATION = ['settings/core/app', 'settings/personalization/seo'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->seed(GatewaySeeder::class);
    }

    public static function forms(): array
    {
        return [
            'mail' => ['settings/core/email', ['mail_domain' => 'https://example.com', 'mail_smtp_password' => 'typed']],
            'maintenance' => ['settings/core/maintenance', ['maintenance_url' => 'typed', 'maintenance_message' => 'Back soon', 'maintenance_button_url' => 'https://example.com']],
            'billing' => ['settings/billing/billing', ['store_redirect_url' => 'https://example.com', 'store_checkout_webhook_url' => 'https://example.com/hook']],
            'helpdesk' => ['settings/helpdesk/settings', ['helpdesk_webhook_url' => 'https://example.com/hook']],
            'services' => ['settings/provisioning/services', ['webhook_renewal_url' => 'https://example.com/hook']],
            'home page' => ['settings/personalization/home', ['theme_home_title' => 'Shop', 'theme_home_redirect_route' => 'https://example.com']],
            'gateway' => ['settings/store/gateway/{gateway}', ['status' => 'active', 'name' => 'Typed', 'minimal_amount' => 0, 'private_key' => 'typed']],
            'security' => ['settings/security/security', ['captcha_secret_key' => 'typed']],
        ];
    }

    #[DataProvider('forms')]
    public function test_the_form_is_saved_only_after_a_recent_confirmation(string $form, array $values): void
    {
        $this->actingAs($this->manager(), 'admin');
        $url = $this->urlOf($form);
        $before = $this->saved();

        foreach ([[], [RequireAdminPassword::SESSION_KEY => time() - RequireAdminPassword::MAX_TIMEOUT_SECONDS - 1]] as $session) {
            $this->withSession($session)->put($url, $values)
                ->assertRedirect(route('admin.password.confirm'))
                ->assertSessionHas('warning', __('auth.confirm.not_saved'));
            $this->putJson($url, $values)->assertStatus(423);
        }

        $this->assertSame($before, $this->saved());
        $this->assertStringNotContainsString('typed', json_encode(session()->all()));
    }

    public function test_every_settings_form_asks_for_the_confirmation_unless_it_is_listed(): void
    {
        $forms = $this->settingsForms();
        $open = $forms->reject(fn (RoutingRoute $route) => in_array('password.confirm.admin', $route->gatherMiddleware(), true));

        $this->assertSame(self::WITHOUT_CONFIRMATION, $open->keys()->sort()->values()->all());
        $this->assertEqualsCanonicalizing(array_column(self::forms(), 0), $forms->keys()->diff(self::WITHOUT_CONFIRMATION)->all());
    }

    public function test_the_administrator_is_told_that_nothing_was_saved_and_comes_back_to_the_form(): void
    {
        $this->actingAs($this->manager(), 'admin');
        $page = route('admin.settings.show', ['card' => 'core', 'uuid' => 'maintenance']);
        $values = ['maintenance_url' => 'pass', 'maintenance_message' => 'Back soon'];

        $this->from($page)->put($this->urlOf('settings/core/maintenance'), $values);
        $this->get(route('admin.password.confirm'))->assertOk()->assertSeeText(__('auth.confirm.not_saved'));
        $this->post(route('admin.password.confirm'), ['password' => 'password'])->assertRedirect($page);

        $this->from($page)->put($this->urlOf('settings/core/maintenance'), $values)->assertRedirect($page)->assertSessionMissing('warning')->assertSessionHasNoErrors();
        $this->assertSame('Back soon', Setting::where('name', 'maintenance_message')->first()->value);
    }

    public function test_a_page_that_is_only_opened_says_nothing_about_a_form(): void
    {
        $this->actingAs($this->manager(), 'admin')->get(route('admin.license.index'))
            ->assertRedirect(route('admin.password.confirm'))->assertSessionMissing('warning');
    }

    private function manager(): Admin
    {
        return $this->createAdminWithPermissions([Permission::MANAGE_SETTINGS, Permission::MANAGE_GATEWAYS, Permission::MANAGE_PERSONALIZATION]);
    }

    /** @return Collection<string, RoutingRoute> the forms of the core, by address without the administration prefix */
    private function settingsForms(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with((string) $route->getName(), 'admin.settings.')
                && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== []
                && ! str_starts_with((string) $route->getName(), 'admin.settings.extensions.')
                && str_starts_with($route->getActionName(), 'App\\Http\\'))
            ->keyBy(fn (RoutingRoute $route) => 'settings/'.explode('settings/', $route->uri(), 2)[1]);
    }

    private function urlOf(string $form): string
    {
        return url(str_replace('{gateway}', (string) Gateway::where('uuid', 'stripe')->firstOrFail()->getRouteKey(), $this->settingsForms()[$form]->uri()));
    }

    private function saved(): array
    {
        return [DB::table('settings')->orderBy('id')->pluck('value', 'name')->all(), DB::table('gateways')->orderBy('id')->pluck('name', 'uuid')->all()];
    }
}
