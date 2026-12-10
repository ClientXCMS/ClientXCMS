<?php

namespace Tests\Feature\Api\Application\Provisioning;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Provisioning\Server;
use App\Services\Core\LocaleService;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Support\FakesHostResolution;
use Tests\TestCase;

class ServerConnectionTestTest extends TestCase
{
    use FakesHostResolution;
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

    protected function setUp(): void
    {
        parent::setUp();
        // .invalid names never resolve through DNS (RFC 6761): only this table answers them.
        $this->fakeHostResolution([
            'panel.example.test' => ['192.0.2.10'],
            'localhost' => ['127.0.0.1', '::1'],
            'dual-stack.invalid' => ['192.0.2.30', '::1'],
        ]);
    }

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

    public function test_a_domain_registrar_connection_test_is_run(): void
    {
        $this->performAction('POST', self::URL, ['servers:test'], [
            'hostname' => 'fake',
            'username' => '',
            'password' => '',
            'type' => 'domain',
        ])->assertOk()->assertJson(['success' => true]);
    }

    public function test_a_panel_given_as_a_url_is_reached(): void
    {
        $this->performAction('POST', self::URL, ['servers:test'], array_merge(self::TARGET, [
            'address' => 'https://panel.example.test/',
            'hostname' => 'https://panel.example.test',
        ]))->assertOk()->assertJson(['success' => true]);
    }

    public function test_a_url_is_checked_only_with_a_web_scheme(): void
    {
        foreach (['localhost://192.0.2.10', 'x://192.0.2.10'] as $target) {
            $this->performAction('POST', self::URL, ['servers:test'], array_merge(self::TARGET, [
                'address' => $target,
                'hostname' => $target,
            ]))->assertJson(['success' => false]);
        }
    }

    public function test_a_server_on_a_private_network_is_reached(): void
    {
        $this->fakeOutgoingHttp();
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));

        $this->performAction('POST', self::URL, ['servers:test'], [
            'address' => '10.0.0.20',
            'hostname' => '10.0.0.20',
            'username' => 'operator',
            'password' => 'operator-secret',
            'port' => 8006,
            'type' => RecordingServerType::UUID,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('10.0.0.20', $driver->received['address'] ?? null);
    }

    public function test_a_link_local_or_loopback_target_is_never_reached(): void
    {
        $this->fakeOutgoingHttp();
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));

        foreach (['169.254.169.254', '127.0.0.1', 'localhost'] as $target) {
            $this->performAction('POST', self::URL, ['servers:test'], [
                'address' => $target,
                'hostname' => $target,
                'username' => 'operator',
                'password' => 'operator-secret',
                'port' => 443,
                'type' => RecordingServerType::UUID,
            ])->assertJson(['success' => false]);

            $this->assertSame([], $driver->received, "the connection test must not reach {$target}");
        }
    }

    public function test_a_host_name_is_reached_only_when_all_its_addresses_are_allowed(): void
    {
        $this->fakeOutgoingHttp();
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));

        foreach (['dual-stack.invalid', 'unresolved.invalid'] as $target) {
            $this->performAction('POST', self::URL, ['servers:test'], [
                'address' => $target,
                'hostname' => $target,
                'username' => 'operator',
                'password' => 'operator-secret',
                'port' => 443,
                'type' => RecordingServerType::UUID,
            ])->assertJson(['success' => false]);

            $this->assertSame([], $driver->received, "every address of {$target} must be checked before the connection test");
        }
    }

    public function test_the_connection_test_stays_on_the_requested_host(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404),
            'https://192.0.2.10/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/']),
            'http://169.254.169.254/*' => Http::response('link-local answer'),
        ]);
        $driver = new RecordingServerType;
        $driver->fetchesTarget = true;
        app('extension')->addProductType(new RecordingProductType($driver));

        $response = $this->performAction('POST', self::URL, ['servers:test'], [
            'address' => '192.0.2.10',
            'hostname' => '192.0.2.10',
            'username' => 'operator',
            'password' => 'operator-secret',
            'port' => 443,
            'type' => RecordingServerType::UUID,
        ]);

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://192.0.2.10/'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));
        $this->assertStringNotContainsString('link-local answer', $response->getContent());
    }

    private function fakeOutgoingHttp(): void
    {
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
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
