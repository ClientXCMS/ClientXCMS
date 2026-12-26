<?php

namespace Tests\Feature\Console;

use App\Core\Auth\PasswordPolicy;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Provisioning\Service;
use App\Notifications\Account\AccountPurgeReminder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PurgeInactiveAccountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo('2026-12-10 02:15:00');
    }

    public function test_the_task_runs_every_night_once_the_setting_is_filled_in(): void
    {
        $this->assertFalse($this->task()->filtersPass($this->app));
        $this->assertTrue($this->boxShownTicked());

        $this->saveSettings(['gdpr_purge_inactive_days' => 365, 'gdpr_purge_scheduled' => 'true']);
        $this->assertTrue($this->task()->filtersPass($this->app));
        $this->assertSame('15 2 * * *', $this->task()->expression);

        $this->saveSettings(['gdpr_purge_inactive_days' => 0, 'gdpr_purge_scheduled' => 'true']);
        $this->assertFalse($this->task()->filtersPass($this->app));
    }

    public function test_a_number_of_days_saved_before_the_task_existed_waits_for_the_staff_to_turn_it_on(): void
    {
        Setting::updateSettings(['gdpr_purge_inactive_days' => 365], null, false);

        $this->assertFalse($this->task()->filtersPass($this->app));
        $this->assertFalse($this->boxShownTicked());

        $this->saveSettings(['gdpr_purge_inactive_days' => 365]);
        $this->assertFalse($this->task()->filtersPass($this->app));
    }

    public function test_an_account_is_deleted_thirty_days_after_its_first_notice(): void
    {
        $this->inactiveFor(365);
        $overdue = $this->customer(now()->subDays(900));

        $this->purge();
        $this->assertNotSoftDeleted($overdue);
        Notification::assertSentTo($overdue, AccountPurgeReminder::class, fn ($notice) => $notice->daysLeft === 30);

        $this->purgeEveryNightFor(29);
        $this->assertNotSoftDeleted($overdue);
        Notification::assertSentToTimes($overdue, AccountPurgeReminder::class, 3);

        $this->purgeEveryNightFor(1);
        $this->assertSoftDeleted($overdue);
    }

    public function test_the_notices_leave_ahead_of_the_end_of_the_period(): void
    {
        $this->inactiveFor(365);
        $customer = $this->customer(now()->subDays(330));

        $this->purge();
        Notification::assertNothingSent();

        $this->purgeEveryNightFor(10);
        Notification::assertSentToTimes($customer, AccountPurgeReminder::class, 1);
        $this->assertNotSoftDeleted($customer);

        $this->purgeEveryNightFor(30);
        $this->assertSoftDeleted($customer);
    }

    public function test_a_customer_who_signs_in_starts_a_new_period_with_new_notices(): void
    {
        $this->inactiveFor(365);
        $customer = $this->customer(now()->subDays(900));
        $this->purge();

        $this->travelTo(now()->addDays(10));
        $customer->update(['last_login' => now()]);
        $this->purgeEveryNightFor(25);
        Notification::assertSentToTimes($customer, AccountPurgeReminder::class, 1);

        $this->travelTo(now()->addDays(400));
        $this->purge();
        $this->assertNotSoftDeleted($customer);
        Notification::assertSentToTimes($customer, AccountPurgeReminder::class, 2);
    }

    public function test_an_account_with_a_suspended_service_is_left_alone(): void
    {
        $this->inactiveFor(365);
        $customer = $this->customer(now()->subDays(900));
        $this->createServiceModel($customer->id, Service::STATUS_SUSPENDED);

        $this->purge();
        $this->purgeEveryNightFor(31);

        $this->assertNotSoftDeleted($customer);
        Notification::assertNothingSent();
    }

    public function test_a_dry_run_names_the_accounts_by_number_and_changes_nothing(): void
    {
        $this->inactiveFor(365);
        $customer = $this->customer(now()->subDays(900));

        $this->artisan('purge:inactive-accounts --dry-run')->expectsOutputToContain('#'.$customer->id)->doesntExpectOutputToContain($customer->email)->assertSuccessful();
        $this->assertFalse($customer->fresh()->hasMetadata('gdpr_purge_reminder_30'));
        Notification::assertNothingSent();

        $this->purge();
        $this->travelTo(now()->addDays(30));
        $this->artisan('purge:inactive-accounts --dry-run')->expectsOutputToContain('Purged: 1')->assertSuccessful();
        $this->assertNotSoftDeleted($customer);
    }

    private function inactiveFor(int $days): void
    {
        Setting::updateSettings(['gdpr_purge_inactive_days' => $days], null, false);
    }

    private function customer(\DateTimeInterface $lastLogin): Customer
    {
        return Customer::factory()->create(['last_login' => $lastLogin, 'created_at' => $lastLogin]);
    }

    private function purge(): void
    {
        $this->artisan('purge:inactive-accounts')->assertSuccessful();
    }

    private function purgeEveryNightFor(int $nights): void
    {
        for ($night = 0; $night < $nights; $night++) {
            $this->travelTo(now()->addDay());
            $this->purge();
        }
    }

    private function task(): Event
    {
        return collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event) => $event->description === 'purge:inactive-accounts');
    }

    private function boxShownTicked(): bool
    {
        $html = $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('GET', route('admin.settings.show', ['card' => 'security', 'uuid' => 'security']))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<input[^>]*name="gdpr_purge_scheduled"[^>]*>/', $html, $box));

        return preg_match('/\schecked\s*>/', $box[0]) === 1;
    }

    private function saveSettings(array $values): void
    {
        $this->withSession([RequireAdminPassword::SESSION_KEY => time()])->performAdminAction('PUT', route('admin.settings.security.security'), $values + [
            'hash_driver' => config('hashing.driver'), 'admin_prefix' => admin_prefix(), 'captcha_driver' => 'none', 'mfa_sms_driver' => 'log',
            PasswordPolicy::SETTING => PasswordPolicy::LEVELS[0],
        ])->assertSessionHasNoErrors();
    }
}
