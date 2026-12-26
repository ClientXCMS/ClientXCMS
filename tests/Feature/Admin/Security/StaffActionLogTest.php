<?php

namespace Tests\Feature\Admin\Security;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\ActionLog;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Role;
use App\Services\Core\LocaleService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\RefreshExtensionDatabase;
use Tests\TestCase;

class StaffActionLogTest extends TestCase
{
    use RefreshDatabase;
    use RefreshExtensionDatabase;

    private Admin $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->actor = Admin::first();
        $this->actor->role->update(['is_admin' => true, 'level' => 100]);
    }

    public function test_a_staff_update_is_logged_with_its_author(): void
    {
        $role = $this->lowerRole();
        $target = $this->staffIn($role, 'jane');

        $this->actingAs($this->actor, 'admin')->put(route('admin.staffs.update', $target), ['email' => 'janet@example.com'] + $this->staffPayload($role, 'jane', 'Janet'))->assertRedirect();

        $this->assertSame('Janet', $target->fresh()->firstname);
        $this->assertSame(1, $this->logged(ActionLog::RESOURCE_UPDATED, Admin::class, $target->id)->count());
    }

    public function test_a_staff_update_that_also_changes_the_password_keeps_the_other_changes(): void
    {
        $role = $this->lowerRole();
        $target = $this->staffIn($role, 'jane');

        $this->actingAs($this->actor, 'admin')->put(route('admin.staffs.update', $target), ['id' => $target->id, 'password' => 'Example-Passw0rd!'] + $this->staffPayload($role, 'jane', 'Janet'))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotSame($target->password, $target->fresh()->password);
        $log = $this->logged(ActionLog::RESOURCE_UPDATED, Admin::class, $target->id)->sole();
        $this->assertSame([['firstname', 'Jane', 'Janet']], $log->entries->map(fn ($entry) => [$entry->attribute, $entry->old_value, $entry->new_value])->all());
    }

    public function test_a_staff_creation_is_logged_with_its_author(): void
    {
        $role = $this->lowerRole();

        $this->actingAs($this->actor, 'admin')->post(route('admin.staffs.store'), $this->staffPayload($role, 'newcomer') + ['password' => 'Password123!'])->assertRedirect();

        $created = Admin::where('username', 'newcomer')->firstOrFail();
        $this->assertSame(1, $this->logged(ActionLog::RESOURCE_CREATED, Admin::class, $created->id)->count(), 'creating a staff account leaves an entry in the action log');
    }

    public function test_a_staff_deletion_is_logged_with_its_author(): void
    {
        $target = $this->staffIn($this->lowerRole(), 'leaver');

        $this->actingAs($this->actor, 'admin')->delete(route('admin.staffs.destroy', $target))->assertRedirect();

        $this->assertSoftDeleted('admins', ['id' => $target->id]);
        $this->assertSame(1, $this->logged(ActionLog::RESOURCE_DELETED, Admin::class, $target->id)->count(), 'deleting a staff account leaves an entry in the action log');
    }

    public function test_a_role_permission_change_is_logged_with_the_permissions_before_and_after(): void
    {
        $role = $this->lowerRole();
        $granted = Permission::where('name', Permission::MANAGE_SETTINGS)->firstOrFail();

        $this->actingAs($this->actor, 'admin')->put(route('admin.roles.update', $role), [
            'name' => $role->name, 'level' => $role->level,
            'permissions' => [$granted->id],
        ])->assertRedirect();

        $this->assertTrue($role->fresh()->permissions->contains('id', $granted->id));
        $log = $this->logged(ActionLog::RESOURCE_UPDATED, Role::class, $role->id)->first();
        $this->assertNotNull($log, 'changing the permissions of a role leaves an entry in the action log');
        $entry = $log->entries()->where('attribute', 'permissions')->firstOrFail();
        $this->assertSame('admin.show_customers', $entry->old_value);
        $this->assertSame(Permission::MANAGE_SETTINGS, $entry->new_value);
    }

    public function test_an_api_key_creation_is_logged_by_name_and_abilities_without_its_value(): void
    {
        $this->confirmed()->post(route('admin.api-keys.store'), ['name' => 'integration', 'is_admin' => '1'])
            ->assertRedirect(route('admin.api-keys.index'));

        $token = $this->actor->tokens()->firstOrFail();
        $log = $this->logged(ActionLog::RESOURCE_CREATED, PersonalAccessToken::class, $token->id)->first();
        $this->assertNotNull($log, 'creating an api key leaves an entry in the action log');
        $this->assertSame(['name' => 'integration', 'abilities' => ['*']], $log->payload);
        $this->assertSame(0, $log->entries()->count());
    }

    public function test_an_api_key_deletion_is_logged_with_its_author(): void
    {
        $token = $this->actor->createToken('integration', ['servers:index'])->accessToken;

        $this->confirmed()->delete(route('admin.api-keys.destroy', $token->id))->assertRedirect(route('admin.api-keys.index'));

        $this->assertNull(PersonalAccessToken::find($token->id));
        $this->assertSame(1, $this->logged(ActionLog::RESOURCE_DELETED, PersonalAccessToken::class, $token->id)->count(), 'deleting an api key leaves an entry in the action log');
    }

    public function test_an_api_key_rotation_is_logged_with_its_author(): void
    {
        $token = $this->actor->createToken('integration', ['servers:index'])->accessToken;

        $this->confirmed()->put(route('admin.api-keys.rotate', $token->id))->assertRedirect(route('admin.api-keys.index'));

        $rotated = $this->actor->tokens()->firstOrFail();
        $this->assertNotSame($token->id, $rotated->id);
        $this->assertSame(1, $this->logged(ActionLog::RESOURCE_DELETED, PersonalAccessToken::class, $token->id)->count(), 'rotating an api key logs the retired key');
        $this->assertSame(1, $this->logged(ActionLog::RESOURCE_CREATED, PersonalAccessToken::class, $rotated->id)->count(), 'rotating an api key logs the new key');
    }

    private function confirmed()
    {
        return $this->actingAs($this->actor, 'admin')->withSession([RequireAdminPassword::SESSION_KEY => now()->unix()]);
    }

    private function lowerRole(): Role
    {
        $role = Role::create(['name' => 'Support', 'level' => 10, 'is_admin' => false, 'is_default' => false]);
        $role->permissions()->sync(Permission::whereIn('name', ['admin.show_customers'])->pluck('id'));

        return $role;
    }

    private function staffIn(Role $role, string $username): Admin
    {
        return Admin::create([
            'firstname' => 'Jane', 'lastname' => 'Doe', 'username' => $username,
            'email' => $username.'@example.com', 'password' => bcrypt('Password123!'),
            'role_id' => $role->id, 'locale' => 'fr_FR',
        ]);
    }

    private function staffPayload(Role $role, string $username, string $firstname = 'Jane'): array
    {
        return [
            'firstname' => $firstname, 'lastname' => 'Doe', 'username' => $username,
            'email' => $username.'@example.com', 'role_id' => $role->id, 'locale' => 'fr_FR',
        ];
    }

    private function logged(string $action, string $model, int $modelId)
    {
        return ActionLog::where('staff_id', $this->actor->id)->where('action', $action)->where('model', $model)->where('model_id', $modelId);
    }
}
