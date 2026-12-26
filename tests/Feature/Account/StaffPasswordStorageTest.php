<?php

namespace Tests\Feature\Account;

use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use App\Services\Core\LocaleService;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class StaffPasswordStorageTest extends TestCase
{
    use RefreshDatabase;

    private const TYPED = 'Typed-Passw0rd-2026!';

    private const EMAIL = 'staff@example.com';

    public function test_install_command_stores_a_hash_of_the_typed_password(): void
    {
        Role::query()->update(['is_default' => false]);
        Role::create(['name' => 'Default', 'level' => 10, 'is_admin' => true, 'is_default' => true]);

        $this->artisan('clientxcms:install-admin', [
            '--email' => self::EMAIL, '--password' => self::TYPED, '--firstname' => 'First', '--lastname' => 'Last',
        ])->assertSuccessful();

        $this->assertStoredAsHashOf(self::TYPED);
    }

    public function test_update_command_stores_a_hash_of_the_typed_password(): void
    {
        $staff = $this->staff();

        $this->artisan('clientxcms:update-admin', [
            'id' => $staff->id, '--email' => self::EMAIL, '--password' => self::TYPED, '--firstname' => 'First', '--lastname' => 'Last',
        ])->assertSuccessful();

        $this->assertStoredAsHashOf(self::TYPED);
    }

    public function test_seeder_stores_a_hash_of_its_password(): void
    {
        Admin::query()->forceDelete();

        $this->seed(AdminSeeder::class);

        $this->assertStoredAsHashOf('password', 'admin@localhost');
    }

    public function test_staff_created_with_a_password_can_use_it(): void
    {
        $this->asAdministrator()->post(route('admin.staffs.store'), $this->form(['password' => self::TYPED]))->assertSessionHasNoErrors();

        $this->assertStoredAsHashOf(self::TYPED);
    }

    public function test_staff_created_without_a_password_gets_an_unknown_hash_and_a_reset_link(): void
    {
        Notification::fake();

        $this->asAdministrator()->post(route('admin.staffs.store'), $this->form())->assertSessionHasNoErrors();

        $this->assertTrue(Hash::isHashed($this->stored()));
        $this->assertFalse(Hash::check('', $this->stored()));
        $this->assertDatabaseHas('admin_password_reset_tokens', ['email' => self::EMAIL]);
    }

    public function test_password_set_by_another_member_is_stored_as_its_hash(): void
    {
        $staff = $this->staff();

        $this->asAdministrator()->put(route('admin.staffs.update', $staff), $this->form(['id' => $staff->id, 'password' => self::TYPED]))
            ->assertSessionHasNoErrors();

        $this->assertStoredAsHashOf(self::TYPED);
    }

    public function test_own_password_change_is_stored_as_its_hash(): void
    {
        $this->actingAs($this->staff(), 'admin')->withSession(['2fa_verified_admin' => true])->put(route('admin.profile.password'), [
            'current_password' => 'password', 'password' => self::TYPED, 'password_confirmation' => self::TYPED,
        ])->assertSessionHasNoErrors();

        $this->assertStoredAsHashOf(self::TYPED);
    }

    public function test_password_chosen_from_the_reset_link_is_stored_as_its_hash(): void
    {
        $token = Password::broker('admins')->createToken($this->staff());

        $this->post(route('admin.password.store'), [
            'token' => $token, 'email' => self::EMAIL, 'password' => self::TYPED, 'password_confirmation' => self::TYPED,
        ])->assertRedirect(route('admin.login'));

        $this->assertStoredAsHashOf(self::TYPED);
    }

    public function test_sign_in_renews_an_outdated_hash_for_the_same_password(): void
    {
        $this->staff();
        $outdated = (new BcryptHasher(['rounds' => 5]))->make(self::TYPED);
        DB::table('admins')->where('email', self::EMAIL)->update(['password' => $outdated]);

        $this->post(route('admin.login'), ['email' => self::EMAIL, 'password' => self::TYPED])->assertSessionHasNoErrors();

        $this->assertNotSame($outdated, $this->stored());
        $this->assertFalse(Hash::needsRehash($this->stored()));
        $this->assertStoredAsHashOf(self::TYPED);
    }

    private function staff(): Admin
    {
        $role = Role::create(['name' => 'Support', 'level' => 10, 'is_admin' => false]);

        return Admin::factory()->create(['role_id' => $role->id, 'email' => self::EMAIL, 'password' => 'password']);
    }

    private function asAdministrator(): self
    {
        $role = Role::create(['name' => 'Owner', 'level' => 100, 'is_admin' => true]);

        return $this->actingAs(Admin::factory()->create(['role_id' => $role->id]), 'admin')->withSession(['2fa_verified_admin' => true]);
    }

    private function form(array $fields = []): array
    {
        return $fields + [
            'firstname' => 'First', 'lastname' => 'Last', 'username' => 'staff', 'email' => self::EMAIL,
            'role_id' => Role::query()->value('id'), 'locale' => array_key_first(LocaleService::getLocalesNames()),
        ];
    }

    private function stored(string $email = self::EMAIL): string
    {
        return (string) DB::table('admins')->where('email', $email)->value('password');
    }

    private function assertStoredAsHashOf(string $typed, string $email = self::EMAIL): void
    {
        $this->assertTrue(Hash::isHashed($this->stored($email)));
        $this->assertTrue(Hash::check($typed, $this->stored($email)));
    }
}
