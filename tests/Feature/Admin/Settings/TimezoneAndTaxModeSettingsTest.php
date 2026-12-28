<?php

namespace Tests\Feature\Admin\Settings;

use App\Http\Controllers\Admin\Settings\SettingsBillingController;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Setting;
use App\Providers\SettingServiceProvider;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TimezoneAndTaxModeSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_24_000004_remove_unused_helpdesk_mail_setting.php';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set('Europe/Paris');
        parent::tearDown();
    }

    private function saveTimezone(string $timezone): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.settings.core.app'), ['app_name' => 'Sample', 'app_env' => 'production', 'app_debug' => 'false', 'app_timezone' => $timezone, 'app_default_locale' => 'fr_FR']);
    }

    private function bootAgain(): void
    {
        $this->app->instance('settings', new SettingsService);
        (new SettingServiceProvider($this->app))->boot();
    }

    private function timezoneInUse(): array
    {
        return [config('app.timezone'), date_default_timezone_get()];
    }

    private function generalPage(): string
    {
        return $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'app']))->assertOk()->getContent();
    }

    private function assertTimezoneSelected(string $timezone, string $page): void
    {
        preg_match('/<select name="app_timezone".*?<\/select>/s', $page, $select);
        $this->assertSame($timezone, $this->selectedTimezone($page));
        $this->assertStringContainsString('aria-describedby="app_timezone_help"', $select[0]);
        $this->assertMatchesRegularExpression('/<p id="app_timezone_help"[^>]*>\s*'.preg_quote(e(__('admin.settings.core.app.fields.app_timezone_help')), '/').'/', $page);
    }

    private function selectedTimezone(string $page): string
    {
        preg_match('/<select name="app_timezone".*?<\/select>/s', $page, $select);
        $this->assertSame(1, preg_match_all('/<option value="([^"]+)"\s+selected/', $select[0], $selected));

        return $selected[1][0];
    }

    private function pendingNotice(string $saved): string
    {
        return e(__('admin.settings.core.app.timezone_pending', ['saved' => $saved, 'current' => 'Europe/Paris']));
    }

    public function test_the_timezone_saved_on_the_page_is_the_one_of_the_application(): void
    {
        $this->saveTimezone('America/New_York')->assertSessionHasNoErrors();

        $this->bootAgain();

        Carbon::setTestNow(Carbon::parse('2026-07-01 02:30:00', 'UTC'));
        $this->assertSame(['America/New_York', 'America/New_York'], $this->timezoneInUse());
        $this->assertSame('2026-06-30 22:30', now()->format('Y-m-d H:i'));
        $page = $this->generalPage();
        $this->assertTimezoneSelected('America/New_York', $page);
        $this->assertStringNotContainsString($this->pendingNotice('America/New_York'), $page);
    }

    public function test_a_timezone_saved_by_a_previous_version_is_applied_once_it_is_chosen(): void
    {
        $this->openPageWithPendingTimezone();

        $this->saveTimezone('America/New_York')->assertSessionHasNoErrors();
        $this->bootAgain();

        $this->assertSame(['America/New_York', 'America/New_York'], $this->timezoneInUse());
    }

    public function test_saving_the_page_without_touching_the_timezone_keeps_the_one_in_use(): void
    {
        $page = $this->openPageWithPendingTimezone();

        $this->saveTimezone($this->selectedTimezone($page))->assertSessionHasNoErrors();
        $this->bootAgain();

        $this->assertSame(['Europe/Paris', 'Europe/Paris'], $this->timezoneInUse());
        $this->assertStringNotContainsString($this->pendingNotice('America/New_York'), $this->generalPage());
    }

    private function openPageWithPendingTimezone(): string
    {
        Setting::updateSettings(['app_timezone' => 'America/New_York'], log: false);
        $this->bootAgain();

        $this->assertSame(['Europe/Paris', 'Europe/Paris'], $this->timezoneInUse());
        $page = $this->generalPage();
        $this->assertTimezoneSelected('Europe/Paris', $page);
        $this->assertStringContainsString($this->pendingNotice('America/New_York'), $page);

        return $page;
    }

    public function test_a_timezone_changed_outside_of_the_page_waits_too(): void
    {
        $this->saveTimezone('America/New_York')->assertSessionHasNoErrors();
        Setting::updateSettings(['app_timezone' => 'Asia/Tokyo'], log: false);

        $this->bootAgain();

        $this->assertSame(['Europe/Paris', 'Europe/Paris'], $this->timezoneInUse());
    }

    public function test_an_unknown_timezone_is_refused(): void
    {
        $this->saveTimezone('Europe/Nowhere')->assertStatus(422)->assertJsonValidationErrors('app_timezone');

        $this->assertSame(0, DB::table('settings')->where('name', 'like', 'app_timezone%')->count());
    }

    #[DataProvider('parisTimezones')]
    public function test_the_application_stays_in_paris_time(array $stored): void
    {
        Setting::updateSettings($stored, log: false);

        $this->bootAgain();

        $this->assertSame(['Europe/Paris', 'Europe/Paris'], $this->timezoneInUse());
        $page = $this->generalPage();
        $this->assertTimezoneSelected('Europe/Paris', $page);
        $this->assertStringNotContainsString($this->pendingNotice($stored['app_timezone'] ?? ''), $page);
    }

    public static function parisTimezones(): array
    {
        return [
            'nothing saved' => [[]],
            'Paris saved by a previous version' => [['app_timezone' => 'Europe/Paris']],
            'an unknown name saved before' => [['app_timezone' => 'test']],
            'an unknown name marked as applied' => [['app_timezone' => 'test', 'app_timezone_applied' => 'test']],
        ];
    }

    public function test_the_tax_mode_shows_its_own_labels(): void
    {
        // BillingServiceProvider declares no card while testing.
        app('settings')->addCard('billing', 'billing.admin.title', 'billing.admin.subheading', 4);
        app('settings')->addCardItem('billing', 'billing', 'billing.admin.settings.title', 'billing.admin.settings.description', 'bi bi-basket2-fill', [SettingsBillingController::class, 'showBilling'], 'admin.manage_settings');

        $page = $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'billing', 'uuid' => 'billing']))->assertOk()->getContent();

        foreach (['store_mode_tax', 'display_product_price'] as $name) {
            preg_match('/<select name="'.$name.'".*?<\/select>/s', $page, $select);
            preg_match_all('/<option value="(\w+)"[^>]*>([^<]+)</', $select[0], $options);
            $this->assertEquals([
                'tax_included' => __("billing.admin.settings.fields.{$name}.included"),
                'tax_excluded' => __("billing.admin.settings.fields.{$name}.excluded"),
            ], array_combine($options[1], array_map('html_entity_decode', $options[2])));
        }
    }

    public function test_the_helpdesk_page_saves_only_its_own_settings(): void
    {
        $this->withSession([RequireAdminPassword::SESSION_KEY => time()]);
        $this->performAdminAction('PUT', url(admin_prefix('settings/helpdesk/settings')), ['helpdesk_ticket_auto_close_days' => 1, 'helpdesk_attachments_max_size' => 1, 'helpdesk_attachments_allowed_types' => 'png', 'helpdesk_reopen_days' => 1])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertEqualsCanonicalizing(
            ['helpdesk_ticket_auto_close_days', 'helpdesk_attachments_max_size', 'helpdesk_attachments_allowed_types', 'helpdesk_reopen_days', 'helpdesk_allow_attachments'],
            DB::table('settings')->where('name', 'like', 'helpdesk\_%')->pluck('name')->all()
        );
    }

    #[DataProvider('storedHelpdeskValues')]
    public function test_the_unused_helpdesk_setting_leaves_the_table_and_can_come_back(string $value, bool $removed): void
    {
        $stored = fn () => DB::table('settings')->where('name', 'helpdesk_smtp_enable')->value('value');
        DB::table('settings')->insert(['name' => 'helpdesk_smtp_enable', 'value' => $value]);
        Cache::put('settings', ['stale' => true]);
        $migration = require database_path(self::MIGRATION);

        $migration->up();
        $migration->up();
        $this->assertSame($removed ? null : $value, $stored());
        $this->assertSame($removed, ! Cache::has('settings'));

        $migration->down();
        $this->assertSame($value, $stored());
    }

    public static function storedHelpdeskValues(): array
    {
        return ['the only value the page could save' => ['0', true], 'a value set by hand' => ['1', false]];
    }
}
