<?php

namespace Tests\Feature\Api\Application\Provisioning;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Provisioning\Server;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class ServerConnectionTestTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'api/application/servers/test';

    private const TARGET = [
        'address' => 'panel.example.test',
        'hostname' => 'panel.example.test',
        'username' => '',
        'password' => '',
        'port' => 443,
        'type' => 'none',
    ];

    public function test_a_token_with_the_test_ability_runs_the_connection_test(): void
    {
        $this->performAction('POST', self::URL, ['servers:test'], self::TARGET)->assertOk()->assertJson(['success' => true]);
    }

    public function test_a_staff_role_with_server_management_runs_the_connection_test(): void
    {
        $this->withToken($this->staffToken([Permission::MANAGE_SERVERS]))->postJson(self::URL, self::TARGET)->assertOk()->assertJson(['success' => true]);
    }

    public function test_a_staff_role_without_server_management_is_refused(): void
    {
        $this->withToken($this->staffToken([Permission::MANAGE_CUSTOMERS]))->postJson(self::URL, self::TARGET)->assertForbidden();
    }

    public function test_a_token_without_the_test_ability_is_refused(): void
    {
        $this->performAction('POST', self::URL, ['servers:index'], ['type' => 'none'])->assertForbidden();
    }

    public function test_stored_credentials_are_kept_for_another_port(): void
    {
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));
        $server = Server::create([
            'name' => 'Stored server',
            'address' => 'panel.example.test',
            'hostname' => 'panel.example.test',
            'status' => 'active',
            'username' => 'stored-user',
            'password' => 'stored-secret',
            'type' => RecordingServerType::UUID,
            'port' => 443,
        ]);

        $this->performAction('POST', self::URL, ['servers:test'], [
            'server_id' => $server->id,
            'type' => RecordingServerType::UUID,
            'port' => '8443',
        ])->assertStatus(422);

        $this->assertSame([], $driver->received);
    }

    public function test_a_port_that_is_not_a_number_is_refused(): void
    {
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));

        $this->performAction('POST', self::URL, ['servers:test'], [
            'address' => 'panel.example.test',
            'hostname' => 'panel.example.test',
            'username' => 'operator',
            'password' => 'operator-secret',
            'port' => '1@elsewhere.example.net',
            'type' => RecordingServerType::UUID,
        ])->assertJson(['success' => false]);

        $this->assertSame([], $driver->received);
    }

    private function staffToken(array $permissions): string
    {
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);
        $role = Admin::first()->role;
        $role->is_admin = false;
        $role->save();
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

        return Admin::first()->createToken('staff', ['servers:test'])->plainTextToken;
    }
}
