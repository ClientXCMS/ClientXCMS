<?php

namespace Tests\Feature\Admin\Settings;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Providers\SettingServiceProvider;
use App\Services\Billing\InvoiceService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SavedSettingIsUsedTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_24_000003_rename_renewal_invoice_delay_setting.php';

    private const OLD = 'days_before_creation_invoice_renewal';

    private const NAME = 'days_before_creation_renewal_invoice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession([RequireAdminPassword::SESSION_KEY => time()]);
        Carbon::setTestNow('2026-08-25 12:00:00');
    }

    private function saveServices(array $values, array $permissions = ['*']): TestResponse
    {
        return $this->performAdminAction('PUT', route('admin.settings.provisioning.services'), $values + [
            self::NAME => 7,
            'days_before_expiration' => 7,
            'services_suspend_after_unpaid_days' => 0,
            'services_renewal_grace_days' => 7,
            'max_subscription_tries' => 7,
        ], $permissions);
    }

    private function serviceExpiringIn(int $days): Service
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id);
        $service->update(['expires_at' => now()->addDays($days), 'invoice_id' => null, 'billing' => 'monthly']);

        return $service;
    }

    public function test_the_saved_delay_moves_the_creation_of_the_renewal_invoice(): void
    {
        $service = $this->serviceExpiringIn(20);

        $this->artisan('services:renewals');
        $this->assertSame(0, Invoice::count());

        $this->saveServices([self::NAME => 20])->assertSessionHasNoErrors();
        $this->artisan('services:renewals');
        $this->artisan('services:renewals');

        $this->assertSame(1, Invoice::count());
        $this->assertNotNull($service->fresh()->invoice_id);
    }

    public function test_the_saved_delay_dates_the_next_billing_of_a_renewal(): void
    {
        foreach ([5, 12] as $delay) {
            $this->saveServices([self::NAME => $delay])->assertSessionHasNoErrors();
            InvoiceService::createInvoiceFromService($this->serviceExpiringIn(5), 'monthly');
        }

        [$late, $early] = ServiceRenewals::orderBy('id')->get()->all();
        $this->assertSame(7, (int) $early->next_billing_on->diffInDays($late->next_billing_on));
    }

    public function test_the_page_shows_the_delay_in_use(): void
    {
        Setting::updateSettings([self::NAME => 23]);

        $page = $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'provisioning', 'uuid' => 'services']))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="'.self::NAME.'")[^>]*value="23"/s', $page);
    }

    public function test_the_delay_is_kept_for_a_staff_member_who_cannot_manage_the_settings(): void
    {
        Setting::updateSettings([self::NAME => 9]);

        $this->saveServices([self::NAME => 20], ['admin.show_invoices'])->assertForbidden();

        $this->assertSame('9', DB::table('settings')->where('name', self::NAME)->value('value'));
    }

    public function test_the_dashboard_lists_the_services_that_expire_within_the_saved_threshold(): void
    {
        $service = $this->serviceExpiringIn(12);
        $link = route('admin.services.show', ['service' => $service]);
        $widget = fn (): string => (string) app('extension')->getAdminCardsWidgets()->first(fn ($widget) => $widget->uuid === 'services')->render();

        $this->assertStringNotContainsString($link, $widget());

        $this->saveServices(['days_before_expiration' => 12])->assertSessionHasNoErrors();

        $this->assertStringContainsString($link, $widget());
    }

    public function test_the_general_page_selects_the_default_language_in_use(): void
    {
        Setting::updateSettings(['app_default_locale' => 'en_GB']);

        $page = $this->performAdminAction('GET', route('admin.settings.show', ['card' => 'core', 'uuid' => 'app']))->assertOk()->getContent();

        preg_match('/<select name="app_default_locale".*?<\/select>/s', $page, $select);
        $this->assertMatchesRegularExpression('/<option value="en_GB"\s+selected/', $select[0]);
    }

    public function test_the_dates_are_written_in_the_default_language(): void
    {
        Setting::updateSettings(['app_default_locale' => 'en_GB'], log: false);
        $this->app->instance('settings', new SettingsService);

        (new SettingServiceProvider($this->app))->boot();

        $this->assertSame('August', Carbon::now()->translatedFormat('F'));
    }

    public static function storedDelays(): array
    {
        return [
            'only the previous name' => [[self::OLD => '15'], [self::NAME => '15']],
            'both names' => [[self::OLD => '15', self::NAME => '9'], [self::OLD => '15', self::NAME => '9']],
            'only the current name' => [[self::NAME => '9'], [self::NAME => '9']],
            'nothing saved' => [[], []],
        ];
    }

    #[DataProvider('storedDelays')]
    public function test_the_delay_already_saved_is_taken_over(array $stored, array $expected): void
    {
        $rows = fn (): array => DB::table('settings')->whereIn('name', [self::OLD, self::NAME])->orderBy('name')->pluck('value', 'name')->all();
        DB::table('settings')->insert(array_map(fn ($name, $value) => compact('name', 'value'), array_keys($stored), $stored));
        Cache::put('settings', ['stale' => true]);
        $migration = require database_path(self::MIGRATION);

        $migration->up();
        $migration->up();

        $this->assertSame($expected, $rows());
        $this->assertSame($stored === [self::OLD => '15'], ! Cache::has('settings'));

        if ($stored === [self::OLD => '15']) {
            $migration->down();
            $this->assertSame($stored, $rows());
        }
    }
}
