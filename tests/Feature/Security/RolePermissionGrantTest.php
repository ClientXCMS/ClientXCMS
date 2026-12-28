<?php

namespace Tests\Feature\Security;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A staff member with "manage roles" whose role is not a full admin role may
 * only grant permissions that their own role holds.
 */
class RolePermissionGrantTest extends TestCase
{
    use RefreshDatabase;

    private Role $role;

    private Admin $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);

        $this->role = Role::create(['name' => 'Role manager', 'level' => 10, 'is_admin' => false]);
        $this->role->permissions()->sync(Permission::whereIn('name', [Permission::MANAGE_ROLES, Permission::MANAGE_STAFF])->pluck('id'));
        $this->manager = Admin::factory()->create(['role_id' => $this->role->id]);
    }

    private function ids(array $names): array
    {
        return Permission::whereIn('name', $names)->pluck('id')->all();
    }

    public function test_cannot_grant_own_role_every_permission(): void
    {
        $this->actingAs($this->manager, 'admin')->put(route('admin.roles.update', $this->role), [
            'name' => 'Role manager', 'level' => 10, 'permissions' => Permission::pluck('id')->all(),
        ])->assertSessionHas('error');

        $manager = $this->manager->fresh();
        $this->assertFalse($manager->can(Permission::MANAGE_EXTENSIONS));
        $this->assertFalse($manager->can(Permission::MANAGE_SETTINGS));
        $this->assertFalse($manager->can(Permission::MANAGE_API_KEYS));
        $this->assertSame(2, $this->role->permissions()->count());
    }

    public function test_cannot_create_a_role_with_permissions_not_held(): void
    {
        $this->actingAs($this->manager, 'admin')->post(route('admin.roles.store'), [
            'name' => 'Escalated', 'level' => 10, 'permissions' => $this->ids([Permission::MANAGE_ROLES, Permission::MANAGE_EXTENSIONS]),
        ])->assertSessionHas('error');

        $this->assertNull(Role::where('name', 'Escalated')->first());
    }

    public function test_can_grant_permissions_it_holds(): void
    {
        $this->actingAs($this->manager, 'admin')->post(route('admin.roles.store'), [
            'name' => 'Junior', 'level' => 5, 'permissions' => $this->ids([Permission::MANAGE_STAFF]),
        ])->assertSessionMissing('error')->assertRedirect();
        $junior = Role::where('name', 'Junior')->firstOrFail();
        $this->assertSame([Permission::MANAGE_STAFF], $junior->permissions()->pluck('name')->all());

        $this->actingAs($this->manager, 'admin')->put(route('admin.roles.update', $junior), [
            'name' => 'Junior', 'level' => 5, 'permissions' => $this->ids([Permission::MANAGE_STAFF, Permission::MANAGE_ROLES]),
        ])->assertSessionMissing('error')->assertRedirect();
        $this->assertSame(2, $junior->permissions()->count());
    }

    public function test_can_keep_permissions_the_edited_role_already_has(): void
    {
        $support = Role::create(['name' => 'Support', 'level' => 5, 'is_admin' => false]);
        $support->permissions()->sync($this->ids([Permission::MANAGE_EXTENSIONS]));

        $this->actingAs($this->manager, 'admin')->put(route('admin.roles.update', $support), [
            'name' => 'Support renamed', 'level' => 5, 'permissions' => $this->ids([Permission::MANAGE_EXTENSIONS, Permission::MANAGE_STAFF]),
        ])->assertSessionMissing('error')->assertRedirect();

        $this->assertSame('Support renamed', $support->fresh()->name);
        $this->assertSame(2, $support->permissions()->count());
    }

    public function test_full_admin_can_grant_any_permission(): void
    {
        $superAdmin = Admin::first();
        $superAdmin->role->update(['is_admin' => true, 'level' => 100]);
        $all = Permission::pluck('id')->all();

        $this->actingAs($superAdmin, 'admin')->put(route('admin.roles.update', $this->role), [
            'name' => 'Role manager', 'level' => 10, 'permissions' => $all,
        ])->assertSessionMissing('error')->assertRedirect();

        $this->assertSame(count($all), $this->role->permissions()->count());
    }

    public function test_cannot_assign_itself_a_role_whose_kept_permissions_it_lacks(): void
    {
        $support = Role::create(['name' => 'Support', 'level' => 5, 'is_admin' => false]);
        $support->permissions()->sync($this->ids([Permission::MANAGE_EXTENSIONS]));

        // Merging its own permissions into the role and raising its level is allowed...
        $this->actingAs($this->manager, 'admin')->put(route('admin.roles.update', $support), [
            'name' => 'Support', 'level' => 10, 'permissions' => $this->ids([Permission::MANAGE_EXTENSIONS, Permission::MANAGE_STAFF, Permission::MANAGE_ROLES]),
        ])->assertSessionMissing('error')->assertRedirect();

        // ...but assigning that role to itself must not grant the permission it lacks.
        $this->actingAs($this->manager, 'admin')->put(route('admin.staffs.update', $this->manager), [
            'id' => $this->manager->id, 'firstname' => 'First', 'lastname' => 'Last', 'email' => $this->manager->email, 'username' => 'manager',
            'role_id' => $support->id, 'locale' => array_key_first(\App\Services\Core\LocaleService::getLocalesNames()),
        ])->assertSessionHas('error');

        $this->assertEquals($this->role->id, $this->manager->fresh()->role_id);
        $this->assertFalse($this->manager->fresh()->can(Permission::MANAGE_EXTENSIONS));
    }

    public function test_cannot_strip_or_delete_a_lower_level_full_admin_role(): void
    {
        $adminRole = Role::create(['name' => 'Junior admin', 'level' => 5, 'is_admin' => true]);

        $this->actingAs($this->manager, 'admin')->put(route('admin.roles.update', $adminRole), [
            'name' => 'Junior admin', 'level' => 5, 'permissions' => $this->ids([Permission::MANAGE_STAFF]),
        ])->assertSessionHas('error');
        $this->assertTrue($adminRole->fresh()->is_admin);

        $this->actingAs($this->manager, 'admin')->delete(route('admin.roles.destroy', $adminRole))->assertSessionHas('error');
        $this->assertNotNull(Role::find($adminRole->id));
    }

    public function test_deleting_a_role_does_not_move_its_staff_into_a_role_the_actor_cannot_assign(): void
    {
        Admin::first()->role->update(['is_admin' => true, 'level' => 100]);
        $support = Role::create(['name' => 'Support', 'level' => 5, 'is_admin' => false]);
        $staff = Admin::factory()->create(['role_id' => $support->id]);

        $this->actingAs($this->manager, 'admin')->delete(route('admin.roles.destroy', $support))->assertSessionHas('error');

        $this->assertNotNull(Role::find($support->id));
        $this->assertEquals($support->id, $staff->fresh()->role_id);
        $this->assertFalse($staff->fresh()->can(Permission::MANAGE_EXTENSIONS));
    }

    public function test_deleting_a_role_moves_its_staff_into_a_default_role_the_actor_can_assign(): void
    {
        Admin::first()->role->update(['is_default' => false]);
        $fallback = Role::create(['name' => 'Fallback', 'level' => 1, 'is_admin' => false, 'is_default' => true]);
        $fallback->permissions()->sync($this->ids([Permission::MANAGE_STAFF]));
        $support = Role::create(['name' => 'Support', 'level' => 5, 'is_admin' => false]);
        $staff = Admin::factory()->create(['role_id' => $support->id]);
        $empty = Role::create(['name' => 'Empty', 'level' => 5, 'is_admin' => false]);

        $this->actingAs($this->manager, 'admin')->delete(route('admin.roles.destroy', $support))->assertSessionMissing('error')->assertRedirect();
        $this->actingAs($this->manager, 'admin')->delete(route('admin.roles.destroy', $empty))->assertSessionMissing('error')->assertRedirect();

        $this->assertNull(Role::find($support->id));
        $this->assertNull(Role::find($empty->id));
        $this->assertEquals($fallback->id, $staff->fresh()->role_id);
    }

    public function test_full_admin_can_delete_a_role_that_has_staff(): void
    {
        $superAdmin = Admin::first();
        $superAdmin->role->update(['is_admin' => true, 'level' => 100]);
        $staff = Admin::factory()->create(['role_id' => $this->role->id]);

        $this->actingAs($superAdmin, 'admin')->delete(route('admin.roles.destroy', $this->role))->assertSessionMissing('error')->assertRedirect();

        $this->assertNull(Role::find($this->role->id));
        $this->assertEquals($superAdmin->role_id, $staff->fresh()->role_id);
    }
}
