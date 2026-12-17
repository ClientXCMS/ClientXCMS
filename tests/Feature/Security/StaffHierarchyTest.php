<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A staff member with "manage staff" must not edit, delete or change the avatar
 * of a staff member whose role is ranked above their own.
 */
class StaffHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private Admin $superAdmin;

    private Role $superRole;

    private Role $managerRole;

    private Admin $manager;

    private string $locale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);

        $this->superAdmin = Admin::first();
        $this->superRole = $this->superAdmin->role;
        $this->superRole->update(['is_admin' => true, 'level' => 100]);

        $this->managerRole = Role::create(['name' => 'Staff manager', 'level' => 10, 'is_admin' => false]);
        $this->managerRole->permissions()->sync(Permission::where('name', Permission::MANAGE_STAFF)->pluck('id'));
        $this->manager = Admin::factory()->create(['role_id' => $this->managerRole->id]);

        $this->locale = array_key_first(\App\Services\Core\LocaleService::getLocalesNames());
    }

    private function payload(Admin $staff, array $overrides = []): array
    {
        return array_merge([
            'id' => $staff->id, 'firstname' => 'First', 'lastname' => 'Last', 'email' => $staff->email, 'username' => 'user'.$staff->id,
            'role_id' => $staff->role_id, 'locale' => $this->locale,
        ], $overrides);
    }

    public function test_cannot_edit_a_higher_level_admin(): void
    {
        $originalEmail = $this->superAdmin->email;
        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $this->superAdmin), $this->payload($this->superAdmin, [
            'email' => 'attacker@evil.test', 'password' => 'Attacker-Pa55word!', 'role_id' => $this->managerRole->id,
        ]))->assertSessionHas('error');

        $victim = $this->superAdmin->fresh();
        $this->assertSame($originalEmail, $victim->email);
        $this->assertFalse(Hash::check('Attacker-Pa55word!', $victim->password));
        $this->assertEquals($this->superRole->id, $victim->role_id);
    }

    public function test_cannot_delete_a_higher_level_admin(): void
    {
        $other = Admin::factory()->create(['role_id' => $this->superRole->id]);
        $this->actingAs($this->manager, 'admin')->delete(route('admin.staffs.destroy', $other))->assertSessionHas('error');
        $this->assertNotNull(Admin::find($other->id));
    }

    public function test_cannot_delete_the_avatar_of_a_higher_level_admin(): void
    {
        $this->actingAs($this->manager, 'admin')->delete(route('admin.staffs.avatar.delete', $this->superAdmin))->assertSessionHas('error');
    }

    public function test_cannot_edit_a_full_admin_at_the_same_level(): void
    {
        $sameLevelAdminRole = Role::create(['name' => 'Admin 10', 'level' => 10, 'is_admin' => true]);
        $admin = Admin::factory()->create(['role_id' => $sameLevelAdminRole->id]);

        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $admin), $this->payload($admin, ['email' => 'attacker@evil.test']))->assertSessionHas('error');
        $this->actingAs($this->manager, 'admin')->delete(route('admin.staffs.destroy', $admin))->assertSessionHas('error');
        $this->assertNotSame('attacker@evil.test', $admin->fresh()->email);
    }

    public function test_cannot_assign_a_full_admin_role_without_being_full_admin(): void
    {
        $sameLevelAdminRole = Role::create(['name' => 'Admin 10', 'level' => 10, 'is_admin' => true]);
        $staff = Admin::factory()->create(['role_id' => $this->managerRole->id]);

        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $staff), $this->payload($staff, ['role_id' => $sameLevelAdminRole->id]))
            ->assertSessionHas('error');
        $this->assertEquals($this->managerRole->id, $staff->fresh()->role_id);
    }

    public function test_can_still_edit_and_delete_a_lower_level_staff(): void
    {
        $lowRole = Role::create(['name' => 'Support', 'level' => 5, 'is_admin' => false]);
        $staff = Admin::factory()->create(['role_id' => $lowRole->id]);

        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $staff), $this->payload($staff, ['email' => 'renamed@example.test']))
            ->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect();
        $this->assertSame('renamed@example.test', $staff->fresh()->email);

        $this->actingAs($this->manager, 'admin')->delete(route('admin.staffs.destroy', $staff))->assertRedirect();
        $this->assertNull(Admin::find($staff->id));
    }

    public function test_can_still_edit_own_account(): void
    {
        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $this->manager), $this->payload($this->manager, ['firstname' => 'Renamed']))
            ->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect();
        $this->assertSame('Renamed', $this->manager->fresh()->firstname);
    }

    public function test_super_admin_can_still_manage_any_staff(): void
    {
        $other = Admin::factory()->create(['role_id' => $this->superRole->id]);

        $this->actingAs($this->superAdmin, 'admin')->put(route('admin.staffs.update', $other), $this->payload($other, ['email' => 'other@example.test']))
            ->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect();
        $this->assertSame('other@example.test', $other->fresh()->email);

        $this->actingAs($this->superAdmin, 'admin')->put(route('admin.staffs.update', $this->manager), $this->payload($this->manager, ['role_id' => $this->superRole->id]))
            ->assertSessionMissing('error')->assertRedirect();
        $this->assertEquals($this->superRole->id, $this->manager->fresh()->role_id);

        $this->actingAs($this->superAdmin, 'admin')->delete(route('admin.staffs.destroy', $other))->assertRedirect();
        $this->assertNull(Admin::find($other->id));
    }

    public function test_cannot_assign_a_role_carrying_permissions_not_held(): void
    {
        $richRole = Role::create(['name' => 'Rich', 'level' => 5, 'is_admin' => false]);
        $richRole->permissions()->sync(Permission::whereIn('name', [Permission::MANAGE_STAFF, Permission::MANAGE_EXTENSIONS])->pluck('id'));
        $lowRole = Role::create(['name' => 'Support', 'level' => 5, 'is_admin' => false]);
        $staff = Admin::factory()->create(['role_id' => $lowRole->id]);

        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $this->manager), $this->payload($this->manager, ['role_id' => $richRole->id]))
            ->assertSessionHas('error');
        $this->assertEquals($this->managerRole->id, $this->manager->fresh()->role_id);

        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $staff), $this->payload($staff, ['role_id' => $richRole->id]))
            ->assertSessionHas('error');
        $this->assertEquals($lowRole->id, $staff->fresh()->role_id);
    }

    public function test_cannot_edit_a_lower_level_staff_holding_permissions_not_held(): void
    {
        $richRole = Role::create(['name' => 'Rich', 'level' => 5, 'is_admin' => false]);
        $richRole->permissions()->sync(Permission::where('name', Permission::MANAGE_EXTENSIONS)->pluck('id'));
        $staff = Admin::factory()->create(['role_id' => $richRole->id]);

        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $staff), $this->payload($staff, ['email' => 'attacker@evil.test', 'password' => 'Attacker-Pa55word!']))
            ->assertSessionHas('error');
        $this->assertNotSame('attacker@evil.test', $staff->fresh()->email);
    }

    public function test_lower_level_full_admin_can_still_delete_higher_level_staff(): void
    {
        $lowAdminRole = Role::create(['name' => 'Junior admin', 'level' => 5, 'is_admin' => true]);
        $lowAdmin = Admin::factory()->create(['role_id' => $lowAdminRole->id]);
        $staff = Admin::factory()->create(['role_id' => $this->managerRole->id]);

        $this->actingAs($lowAdmin, 'admin')->delete(route('admin.staffs.avatar.delete', $staff))->assertRedirect();
        $this->actingAs($lowAdmin, 'admin')->delete(route('admin.staffs.destroy', $staff))->assertRedirect();
        $this->assertNull(Admin::find($staff->id));
    }
}
