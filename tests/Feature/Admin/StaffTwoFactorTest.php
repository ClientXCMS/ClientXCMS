<?php

namespace Tests\Feature\Admin;

use App\Models\ActionLog;
use App\Models\Admin\Admin;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class StaffTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ABCDEFGHIJKLMNOP';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminSeeder::class);
    }

    private function colleagueWithTwoFactor(): Admin
    {
        $colleague = $this->createAdminModel();
        $colleague->twoFactorEnable(self::SECRET);

        return $colleague;
    }

    private function logs(): int
    {
        return ActionLog::where('action', ActionLog::TWO_FACTOR_DISABLED)->count();
    }

    public function test_a_full_administrator_disables_the_two_factor_authentication_of_a_colleague(): void
    {
        $colleague = $this->colleagueWithTwoFactor();

        $this->performAdminAction('DELETE', route('admin.staffs.2fa.disable', $colleague))
            ->assertRedirect()
            ->assertSessionHas('success', __('client.profile.2fa.disabled'))
            ->assertSessionMissing('2fa_verified_admin');

        $colleague = Admin::find($colleague->id);
        $this->assertFalse($colleague->twoFactorEnabled());
        $this->assertFalse($colleague->hasMetadata('2fa_recovery_codes'));
        $this->assertDatabaseHas('action_logs', [
            'action' => ActionLog::TWO_FACTOR_DISABLED,
            'model' => Admin::class,
            'model_id' => $colleague->id,
            'staff_id' => Admin::first()->id,
        ]);
    }

    public function test_the_log_only_holds_what_was_disabled(): void
    {
        $this->performAdminAction('DELETE', route('admin.staffs.2fa.disable', $this->createAdminModel()))->assertRedirect();

        $this->assertSame(0, $this->logs());
    }

    public function test_a_limited_role_leaves_the_two_factor_authentication_of_a_colleague(): void
    {
        $colleague = $this->colleagueWithTwoFactor();

        foreach ([['admin.manage_staff'], ['admin.manage_metadata']] as $permissions) {
            $this->performAdminAction('DELETE', route('admin.staffs.2fa.disable', $colleague), [], $permissions)->assertForbidden();
        }

        $this->assertTrue(Admin::find($colleague->id)->twoFactorEnabled());
        $this->assertSame(0, $this->logs());
    }

    public function test_an_administrator_uses_the_profile_for_the_own_account(): void
    {
        $admin = Admin::first();
        $admin->twoFactorEnable(self::SECRET);
        $this->withSession(['2fa_verified_admin' => $admin->id]);

        $this->performAdminAction('DELETE', route('admin.staffs.2fa.disable', $admin))->assertForbidden();
        $this->performAdminAction('GET', route('admin.staffs.show', $admin))
            ->assertOk()
            ->assertDontSee(route('admin.staffs.2fa.disable', $admin), false);

        $this->assertTrue(Admin::find($admin->id)->twoFactorEnabled());
    }

    public function test_the_session_of_an_account_stays_verified_when_it_disables_its_own(): void
    {
        $accounts = [
            'admin' => [Admin::first(), 'admin.profile.2fa'],
            'web' => [$this->createCustomerModel(), 'front.profile.2fa'],
        ];
        foreach ($accounts as $guard => [$account, $route]) {
            $account->twoFactorEnable(self::SECRET);

            $this->be($account, $guard)
                ->withSession(["2fa_verified_{$guard}" => $account->id])
                ->post(route($route), ['2fa' => (new Google2FA)->getCurrentOtp(self::SECRET)])
                ->assertSessionHas('success', __('client.profile.2fa.disabled'))
                ->assertSessionHas("2fa_verified_{$guard}", $account->id);

            $this->assertFalse($account->fresh()->twoFactorEnabled(), $guard);
        }
    }

    public function test_the_page_of_a_colleague_shows_the_button_when_it_can_be_used(): void
    {
        $colleague = $this->colleagueWithTwoFactor();
        $url = route('admin.staffs.2fa.disable', $colleague);
        $page = route('admin.staffs.show', $colleague);

        $this->performAdminAction('GET', $page)->assertOk()->assertSee($url, false)->assertSee(__('admin.customers.show.disable2fa'));
        $this->performAdminAction('GET', $page, [], ['admin.manage_staff'])->assertOk()->assertDontSee($url, false);

        $colleague->twoFactorDisable();
        $this->performAdminAction('GET', $page)->assertOk()->assertDontSee($url, false);
    }
}
