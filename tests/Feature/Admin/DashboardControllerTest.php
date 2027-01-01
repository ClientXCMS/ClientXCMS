<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use App\Models\Provisioning\Service;
use App\Models\ScheduledTaskRun;
use App\Services\Core\ScheduledTasksHealthService;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard()
    {
        $response = $this->performAdminAction('GET', '/admin/dashboard');
        $response->assertStatus(200);
    }

    public function test_cron_failure_is_visible_and_escaped_for_admin_with_logs_permission()
    {
        app('translator')->addLines([
            'admin.dashboard.cron_task_failed' => 'La tâche planifiée « :task » a échoué le :date. Erreur : :message',
        ], 'fr');
        Setting::updateSettings([ScheduledTasksHealthService::HEARTBEAT_SETTING => now()], null, false);
        ScheduledTaskRun::create([
            'task_name' => 'services:renewals',
            'status' => ScheduledTaskRun::STATUS_FAILED,
            'executed_at' => now(),
            'error_message' => '<script>alert(1)</script>',
        ]);

        $response = $this->performAdminAction('GET', '/admin/dashboard', [], [Permission::SHOW_LOGS]);

        $response->assertOk();
        $response->assertSee('services:renewals');
        $response->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $response->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_cron_details_are_hidden_without_logs_permission()
    {
        Setting::updateSettings([ScheduledTasksHealthService::HEARTBEAT_SETTING => now()], null, false);
        ScheduledTaskRun::create([
            'task_name' => 'secret:scheduled-task',
            'status' => ScheduledTaskRun::STATUS_FAILED,
            'executed_at' => now(),
            'error_message' => 'dangerous cron detail',
        ]);

        $response = $this->performAdminAction('GET', '/admin/dashboard', [], [Permission::MANAGE_SETTINGS]);

        $response->assertOk();
        $response->assertDontSee('secret:scheduled-task');
        $response->assertDontSee('dangerous cron detail');
    }

    public function test_paid_renewals_refused_by_a_server_are_announced_to_the_staff_who_see_the_services()
    {
        [$driver, $refused, $renewed] = $this->servicesWithARefusedRenewal();

        $this->performAdminAction('GET', '/admin/dashboard', [], [Permission::SHOW_SERVICES])->assertOk()
            ->assertSee(__('admin.dashboard.renewals_refused', ['count' => 1]))
            ->assertSee('<a class="underline" href="'.e(self::refusedServicesUrl()).'">'.e(__('admin.dashboard.renewals_refused_link')).'</a>', false)
            ->assertDontSee('Quota reached');
        $this->performAdminAction('GET', '/admin/dashboard', [], [Permission::MANAGE_SETTINGS])->assertOk()
            ->assertDontSee(__('admin.dashboard.renewals_refused', ['count' => 1]))
            ->assertDontSee(self::refusedServicesUrl());

        $driver->renewRefusal = null;
        $refused->fresh()->retryServerRenewal();
        $this->performAdminAction('GET', '/admin/dashboard', [], [Permission::SHOW_SERVICES])->assertOk()
            ->assertDontSee(self::refusedServicesUrl());
    }

    public function test_an_ended_service_is_not_announced_among_the_refused_renewals()
    {
        [, $refused] = $this->servicesWithARefusedRenewal();
        Service::whereKey($refused->id)->update(['status' => Service::STATUS_EXPIRED]);

        $this->performAdminAction('GET', '/admin/dashboard', [], [Permission::SHOW_SERVICES])->assertOk()
            ->assertDontSee(self::refusedServicesUrl());
    }

    public function test_the_list_of_services_shows_the_refused_renewals_only_when_it_is_asked_to()
    {
        [, $refused, $renewed] = $this->servicesWithARefusedRenewal();

        $this->performAdminAction('GET', self::refusedServicesUrl(), [], [Permission::SHOW_SERVICES])->assertOk()
            ->assertSee(route('admin.services.show', $refused))->assertDontSee(route('admin.services.show', $renewed))
            ->assertSee(__('provisioning.admin.services.renewals.refused.filter'));
        $this->performAdminAction('GET', route('admin.services.index'), [], [Permission::SHOW_SERVICES])->assertOk()
            ->assertSee(route('admin.services.show', $refused))->assertSee(route('admin.services.show', $renewed));
        $this->performAdminAction('GET', self::refusedServicesUrl(), [], [Permission::MANAGE_SETTINGS])->assertForbidden();
    }

    private static function refusedServicesUrl(): string
    {
        // Brackets left as they are: the filters of the list read the address without decoding its keys.
        return route('admin.services.index').'?filter[renewal_refused]=refused';
    }

    /** @return array{RecordingServerType, Service, Service} */
    private function servicesWithARefusedRenewal(): array
    {
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));
        $services = [];
        foreach (['Quota reached', null] as $refusal) {
            $service = $this->createServiceModel($this->createCustomerModel()->id);
            $service->forceFill(['type' => RecordingServerType::UUID, 'billing' => 'monthly'])->saveQuietly();
            $driver->renewRefusal = $refusal;
            $service->fresh()->renew();
            $services[] = $service->fresh();
        }

        return [$driver, ...$services];
    }

    public function test_admin_earn_requires_password_confirmation()
    {
        $this->seed(AdminSeeder::class);

        $this->actingAs(Admin::first(), 'admin');

        session()->forget(RequireAdminPassword::SESSION_KEY);

        $response = $this->get('/admin/earn');

        $response->assertRedirect('/admin/confirm-password');
    }

    public function test_admin_earn_after_password_confirmed()
    {
        $this->seed(AdminSeeder::class);
        $this->actingAs(Admin::first(), 'admin');
        session()->put(RequireAdminPassword::SESSION_KEY, time());

        $response = $this->get('/admin/earn');
        $response->assertStatus(200);
        $response->assertViewIs('admin.dashboard.earn');
    }

    public function test_admin_license_requires_password_confirmation()
    {
        $this->seed(AdminSeeder::class);
        $this->actingAs(Admin::first(), 'admin');
        session()->forget(RequireAdminPassword::SESSION_KEY);

        $response = $this->get('/admin/license');
        $response->assertRedirect('/admin/confirm-password');
    }

    public function test_admin_license_after_password_confirmed()
    {
        $this->seed(AdminSeeder::class);
        $this->actingAs(Admin::first(), 'admin');
        session()->put(RequireAdminPassword::SESSION_KEY, time());
        $response = $this->get('/admin/license');
        $response->assertStatus(200);
    }

    public function test_admin_earn_with_invalid_permission()
    {
        $this->seed(AdminSeeder::class);
        $this->actingAs(Admin::first(), 'admin');
        session()->put(RequireAdminPassword::SESSION_KEY, time());
        $response = $this->performAdminAction('GET', '/admin/earn', [], ['admin.dashboard']);
        $response->assertStatus(403);
    }

    public function test_admin_license()
    {
        $this->seed(AdminSeeder::class);
        $this->actingAs(Admin::first(), 'admin');
        session()->put(RequireAdminPassword::SESSION_KEY, time());
        $response = $this->performAdminAction('GET', '/admin/license');
        $response->assertStatus(200);
    }

    public function test_admin_license_with_invalid_permission()
    {
        $this->seed(AdminSeeder::class);
        $this->actingAs(Admin::first(), 'admin');
        session()->put(RequireAdminPassword::SESSION_KEY, time());
        $response = $this->performAdminAction('GET', '/admin/license', [], ['admin.dashboard']);
        $response->assertStatus(403);
    }
}
