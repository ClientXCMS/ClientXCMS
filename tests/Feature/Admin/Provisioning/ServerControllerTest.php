<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Provisioning\Server;
use App\Services\Core\LocaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\Support\FakesHostResolution;
use Tests\TestCase;

class ServerControllerTest extends TestCase
{
    const API_URL = 'admin/servers';

    const TEST_ENDPOINT = 'admin/testservers';

    const RECORDING_TYPE = RecordingServerType::UUID;

    use FakesHostResolution;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // .invalid names never resolve through DNS (RFC 6761): only this table answers them.
        $this->fakeHostResolution([
            'test.com' => ['192.0.2.20'],
            'test2.com' => ['192.0.2.21'],
            'panel.example.com' => ['192.0.2.22'],
            'attacker.example.net' => ['192.0.2.23'],
            'localhost' => ['127.0.0.1', '::1'],
            'dual-stack.invalid' => ['192.0.2.30', '::1'],
        ]);
    }

    public function test_admin_server_index(): void
    {
        $response = $this->performAdminAction('GET', self::API_URL);
        $response->assertStatus(200);
    }

    public function test_admin_server_delete(): void
    {
        $id = Server::create([
            'name' => 'Test Server',
            'address' => 'test.com',
            'hostname' => 'test.com',
            'status' => 'active',
            'username' => 'XXXX',
            'password' => 'XXXX',
            'type' => 'none',
            'port' => 443,
        ])->id;
        $response = $this->performAdminAction('DELETE', self::API_URL."/{$id}");
        $response->assertStatus(302);
        $response->assertSessionHas('success');
    }

    public function test_admin_server_index_without_permission(): void
    {
        $response = $this->performAdminAction('GET', self::API_URL, [], ['admin.manage_products']);
        $response->assertStatus(403);
    }

    public function test_admin_server_get(): void
    {
        $id = Server::create([
            'name' => 'Test Server',
            'address' => 'test.com',
            'hostname' => 'test.com',
            'status' => 'active',
            'username' => 'XXXX',
            'password' => 'XXXX',
            'type' => 'none',
            'port' => 443,
        ])->id;
        $response = $this->performAdminAction('GET', self::API_URL."/{$id}");
        $response->assertStatus(200);

    }

    public function test_admin_server_show_never_renders_stored_credentials(): void
    {
        $id = $this->createServerWithCredentials('Test Server', 'test.com', 'stored-secret-7QZ');

        $response = $this->performAdminAction('GET', self::API_URL."/{$id}");

        $response->assertStatus(200);
        $response->assertDontSee('stored-secret-7QZ');
        $response->assertSee(__('admin.blanktochange'));
        $response->assertSee('autocomplete="new-password"', false);
    }

    public function test_admin_server_show_keeps_the_domain_username_and_announces_the_saved_password(): void
    {
        $id = Server::create([
            'name' => 'Registrar',
            'address' => 'registrar.test',
            'hostname' => 'registrar.test',
            'status' => 'active',
            'username' => 'REGISTRAR_API_KEY_ENV',
            'password' => 'REGISTRAR_SECRET_ENV',
            'type' => 'domain',
            'port' => 443,
        ])->id;

        $response = $this->performAdminAction('GET', self::API_URL."/{$id}");

        $response->assertStatus(200);
        $response->assertSee('REGISTRAR_API_KEY_ENV');
        $response->assertDontSee('REGISTRAR_SECRET_ENV');
        $response->assertSee(__('admin.secret.saved'));
    }

    public function test_admin_server_show_without_permission(): void
    {
        $id = $this->createServerWithCredentials();

        $response = $this->performAdminAction('GET', self::API_URL."/{$id}", [], ['admin.manage_products']);

        $response->assertStatus(403);
    }

    public function test_admin_server_update(): void
    {
        $id = Server::create([
            'name' => 'Test Server',
            'address' => 'test.com',
            'hostname' => 'test.com',
            'status' => 'active',
            'username' => 'XXXX',
            'password' => 'XXXX',
            'type' => 'none',
            'port' => 443,
        ])->id;
        $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", [
            'name' => 'Test Server',
            'address' => 'test2.com',
            'hostname' => 'test2.com',
            'status' => 'active',
            'type' => 'none',
            'username' => 'XXXX',
            'password' => 'XXXX',
            'port' => 443,
        ]);
        $response->assertStatus(302);
        $response->assertSessionHas('success');

    }

    public function test_admin_server_create(): void
    {
        $response = $this->performAdminAction('GET', self::API_URL);
        $response->assertStatus(200);
    }

    public function test_admin_server_store(): void
    {
        $response = $this->performAdminAction('POST', self::API_URL, [
            'name' => 'Test Server',
            'address' => 'test.com',
            'hostname' => 'test.com',
            'status' => 'active',
            'username' => 'XXXX',
            'password' => 'XXXX',
            'type' => 'none',
            'port' => 443,
        ]);
        $response->assertStatus(302);
        $response->assertSessionHas('success');
    }

    #[DataProvider('incompleteServers')]
    public function test_a_new_server_needs_its_mandatory_fields_and_a_known_type(string $field, array $value): void
    {
        $server = array_diff_key(['name' => 'Test Server', 'address' => 'test.com', 'hostname' => 'test.com', 'port' => 443, 'username' => 'XXXX', 'password' => 'XXXX', 'type' => 'none'], [$field => true]) + $value;

        $this->performAction('POST', 'api/application/servers', ['servers:store'], $server)->assertStatus(422)->assertJsonValidationErrors($field);
        $this->performAdminAction('POST', self::API_URL, $server)->assertStatus(422)->assertJsonValidationErrors($field);

        $this->assertSame(0, Server::count());
    }

    public static function incompleteServers(): array
    {
        return [
            'no type' => ['type', []],
            'an empty type' => ['type', ['type' => '']],
            'an unknown type' => ['type', ['type' => 'nowhere']],
            'no name' => ['name', []],
            'no user name' => ['username', []],
            'no password' => ['password', []],
        ];
    }

    public function test_the_api_creates_a_complete_server(): void
    {
        $this->performAction('POST', 'api/application/servers', ['servers:store'], ['name' => 'Test Server', 'address' => 'test.com', 'hostname' => 'test.com', 'port' => 443, 'username' => 'XXXX', 'password' => 'XXXX', 'type' => 'none'])->assertCreated();

        $this->assertSame(['none'], Server::pluck('type')->all());
    }

    public function test_admin_server_update_without_credentials(): void
    {
        $id = $this->createServerWithCredentials();
        $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", [
            'name' => 'Renamed Server',
            'address' => 'test.com',
            'hostname' => 'test.com',
            'status' => 'active',
            'type' => 'none',
            'username' => '',
            'password' => '',
            'port' => 443,
        ]);
        $response->assertStatus(302);
        $response->assertSessionHas('success');
        $server = Server::find($id);
        $this->assertEquals('Renamed Server', $server->name);
        $this->assertEquals('aa', $server->username);
        $this->assertEquals('aa', $server->password);
    }

    public function test_admin_server_update_address_without_credentials_is_refused(): void
    {
        $id = $this->createServerWithCredentials();
        $this->performAdminAction('GET', self::API_URL);

        $response = $this->from(self::API_URL."/{$id}")->put(self::API_URL."/{$id}", [
            'name' => 'Test Server',
            'address' => 'test2.com',
            'hostname' => 'test2.com',
            'status' => 'active',
            'type' => 'none',
            'username' => '',
            'password' => '',
            'port' => 443,
        ]);

        $response->assertRedirect(self::API_URL."/{$id}");
        $response->assertSessionHasErrors(['password' => __('provisioning.admin.servers.credentials_required')]);
        $this->assertEquals('test.com', Server::find($id)->address);
    }

    public function test_changing_the_port_without_credentials_is_refused(): void
    {
        $id = $this->createServerWithCredentials('Test Server', 'test.com', 'stored-secret-7QZ');
        $input = ['name' => 'Renamed', 'address' => 'test.com', 'hostname' => 'test.com', 'status' => 'active', 'type' => 'none'];
        $this->performAdminAction('GET', self::API_URL, [], ['admin.manage_servers']);

        $this->from(self::API_URL."/{$id}")->put(self::API_URL."/{$id}", $input + ['port' => 4443])
            ->assertSessionHasErrors(['password' => __('provisioning.admin.servers.credentials_required')]);
        $this->assertSame(443, (int) Server::find($id)->port);

        $this->put(self::API_URL."/{$id}", $input + ['port' => 443])->assertRedirect()->assertSessionHasNoErrors();
        $this->put(self::API_URL."/{$id}", $input + ['port' => 4443, 'username' => 'new-user', 'password' => 'new-secret'])->assertRedirect()->assertSessionHasNoErrors();
        $server = Server::find($id);
        $this->assertSame(['Renamed', 4443, 'new-user', 'new-secret'], [$server->name, (int) $server->port, $server->username, $server->password]);
    }

    public function test_changing_the_type_without_credentials_is_refused_and_prints_nothing(): void
    {
        $id = $this->createServerWithCredentials('Test Server', 'test.com', 'stored-secret-7QZ');
        Server::find($id)->update(['username' => 'stored-user-7QZ']);
        $input = ['name' => 'Test Server', 'address' => 'test.com', 'hostname' => 'test.com', 'status' => 'active', 'type' => 'domain', 'port' => 443];
        $this->performAdminAction('GET', self::API_URL, [], ['admin.manage_servers']);

        $this->from(self::API_URL."/{$id}")->put(self::API_URL."/{$id}", $input)->assertRedirect(self::API_URL."/{$id}")
            ->assertSessionHasErrors(['password' => __('provisioning.admin.servers.credentials_required')]);
        $this->assertSame('none', Server::find($id)->type);
        $this->get(self::API_URL."/{$id}")->assertOk()->assertDontSee('stored-secret-7QZ')->assertDontSee('stored-user-7QZ');

        $this->put(self::API_URL."/{$id}", $input + ['username' => 'NEW_KEY_ENV', 'password' => 'NEW_SECRET_ENV'])->assertRedirect()->assertSessionHasNoErrors();
        $server = Server::find($id);
        $this->assertSame(['domain', 'NEW_KEY_ENV', 'NEW_SECRET_ENV'], [$server->type, $server->username, $server->password]);

        // Same type, blank fields: the stored credentials are kept.
        $this->put(self::API_URL."/{$id}", ['name' => 'Renamed'] + $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', 'NEW_SECRET_ENV'], [Server::find($id)->name, Server::find($id)->password]);
    }

    public function test_admin_server_test_never_hands_the_stored_credentials_to_another_type(): void
    {
        $id = $this->createServerWithCredentials('Test Server', 'test.com', 'stored-secret-7QZ');

        $this->performAdminAction('GET', self::TEST_ENDPOINT.'?'.http_build_query(['server_id' => $id, 'type' => 'domain']), [], ['admin.manage_servers'])
            ->assertUnprocessable()->assertJsonPath('success', false);
    }

    public function test_admin_server_update_without_permission(): void
    {
        $id = $this->createServerWithCredentials();
        $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", [
            'name' => 'Renamed Server',
            'address' => 'test.com',
            'hostname' => 'test.com',
            'status' => 'active',
            'type' => 'none',
            'port' => 443,
        ], ['admin.manage_products']);
        $response->assertStatus(403);
        $this->assertEquals('Test Server', Server::find($id)->name);
    }

    public function test_admin_server_address_change_without_permission_is_forbidden_whatever_the_stored_credentials(): void
    {
        $withCredentials = $this->createServerWithCredentials();
        $withoutCredentials = $this->createServerWithCredentials('Bare Server', 'bare.test', '');
        foreach ([$withCredentials, $withoutCredentials] as $id) {
            $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", [
                'name' => 'Renamed Server',
                'address' => 'elsewhere.test',
                'hostname' => 'elsewhere.test',
                'status' => 'active',
                'type' => 'none',
                'port' => 443,
            ], ['admin.manage_products']);
            $response->assertStatus(403);
            $this->assertNotEquals('elsewhere.test', Server::find($id)->address);
        }
    }

    public function test_admin_server_update_with_address_as_array_is_a_validation_error(): void
    {
        $id = $this->createServerWithCredentials();
        $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", [
            'name' => 'Test Server',
            'address' => ['elsewhere.test'],
            'hostname' => 'test.com',
            'status' => 'active',
            'type' => 'none',
            'port' => 443,
        ]);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['address']);
        $this->assertEquals('test.com', Server::find($id)->address);
    }

    private function createServerWithCredentials(string $name = 'Test Server', string $address = 'test.com', string $secret = 'aa'): int
    {
        return Server::create([
            'name' => $name,
            'address' => $address,
            'hostname' => $address,
            'status' => 'active',
            'username' => $secret,
            'password' => $secret,
            'type' => 'none',
            'port' => 443,
        ])->id;
    }

    public function test_admin_server_test_bad_parameters(): void
    {
        $response = $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'server_id' => -1,
        ]);
        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'message' => 'Server not found',
        ]);
    }

    public function test_admin_server_test_simple_successfully(): void
    {
        $this->fakeOutgoingHttp();
        $response = $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'address' => '192.0.2.10',
            'hostname' => '192.0.2.10',
            'username' => '',
            'password' => '',
            'port' => 443,
            'type' => 'none',
        ]);
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'message',
        ]);
        $response->assertJson([
            'success' => true,
        ]);
    }

    public function test_admin_server_test_server_id_successfully(): void
    {
        $id = Server::create([
            'name' => 'Test Server',
            'address' => 'test.com',
            'hostname' => 'test.com',
            'status' => 'active',
            'username' => 'XXXX',
            'password' => 'XXXX',
            'type' => 'none',
            'port' => 443,
        ])->id;
        $response = $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'server_id' => $id,
        ]);
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'message',
        ]);
        $response->assertJson([
            'success' => true,
        ]);
    }

    public function test_admin_server_test_hands_the_stored_credentials_to_the_driver(): void
    {
        $driver = $this->registerRecordingServerType();
        $id = $this->createRecordedServer();

        $response = $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'server_id' => $id,
            'type' => self::RECORDING_TYPE,
        ]);

        $response->assertStatus(200);
        $this->assertSame('stored-user', $driver->received['username'] ?? null);
        $this->assertSame('stored-secret', $driver->received['password'] ?? null);
    }

    public function test_admin_server_test_never_sends_the_stored_credentials_to_another_address(): void
    {
        $driver = $this->registerRecordingServerType();
        $id = $this->createRecordedServer();

        $response = $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'server_id' => $id,
            'type' => self::RECORDING_TYPE,
            'address' => 'attacker.example.net',
        ]);

        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
        $this->assertSame([], $driver->received);
    }

    public function test_admin_server_test_hands_the_stored_credentials_for_the_stored_port(): void
    {
        $driver = $this->registerRecordingServerType();
        $id = $this->createRecordedServer();

        $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'server_id' => $id,
            'type' => self::RECORDING_TYPE,
            'address' => 'panel.example.com',
            'port' => '443',
        ])->assertOk();

        $this->assertSame('stored-secret', $driver->received['password'] ?? null);
    }

    public function test_admin_server_test_never_sends_the_stored_credentials_to_another_port(): void
    {
        $driver = $this->registerRecordingServerType();
        $id = $this->createRecordedServer();

        $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'server_id' => $id,
            'type' => self::RECORDING_TYPE,
            'address' => 'panel.example.com',
            'port' => '1@elsewhere.example.net',
        ]);

        $this->assertSame([], $driver->received);
    }

    public function test_admin_server_test_only_accepts_a_port_number(): void
    {
        $driver = $this->registerRecordingServerType();

        $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'type' => self::RECORDING_TYPE,
            'address' => 'panel.example.com',
            'username' => 'caller-user',
            'password' => 'caller-secret',
            'port' => '1@elsewhere.example.net',
        ])->assertJson(['success' => false]);

        $this->assertSame([], $driver->received);
    }

    public function test_admin_server_test_reaches_a_domain_registrar(): void
    {
        $response = $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'address' => '',
            'hostname' => 'fake',
            'username' => '',
            'password' => '',
            'type' => 'domain',
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);
    }

    public function test_admin_server_test_reaches_a_server_on_a_private_network(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();

        $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'type' => self::RECORDING_TYPE,
            'address' => '192.168.10.20',
            'hostname' => '10.0.0.20',
            'username' => 'caller-user',
            'password' => 'caller-secret',
            'port' => '8006',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('192.168.10.20', $driver->received['address'] ?? null);
    }

    public function test_admin_server_test_reaches_a_panel_given_as_a_url(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();

        $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'type' => self::RECORDING_TYPE,
            'address' => 'https://panel.example.com/',
            'hostname' => 'https://panel.example.com',
            'username' => 'caller-user',
            'password' => 'caller-secret',
            'port' => '443',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('https://panel.example.com/', $driver->received['address'] ?? null);
    }

    public function test_admin_server_test_never_connects_to_a_url_on_the_machine_itself(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();

        foreach (['https://169.254.169.254/', 'https://[::1]:8006', 'http://localhost:8080/api', 'localhost://192.0.2.10', 'x://192.0.2.10'] as $target) {
            $this->performAdminAction('GET', self::TEST_ENDPOINT, [
                'type' => self::RECORDING_TYPE,
                'address' => 'panel.example.com',
                'hostname' => $target,
                'username' => 'caller-user',
                'password' => 'caller-secret',
                'port' => '443',
            ])->assertJson(['success' => false]);

            $this->assertSame([], $driver->received, "the connection test must not reach {$target}");
        }
    }

    public function test_admin_server_test_runs_without_an_optional_host_name(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();

        $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'type' => self::RECORDING_TYPE,
            'address' => 'panel.example.com',
            'hostname' => '',
            'username' => 'caller-user',
            'password' => 'caller-secret',
            'port' => '443',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('panel.example.com', $driver->received['address'] ?? null);
    }

    public function test_admin_server_test_never_connects_to_the_machine_itself_or_a_link_local_service(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();

        foreach (['169.254.169.254', '127.0.0.1', 'localhost', '[::1]', '169.254.169.254/latest#'] as $target) {
            $this->performAdminAction('GET', self::TEST_ENDPOINT, [
                'type' => self::RECORDING_TYPE,
                'address' => $target,
                'username' => 'caller-user',
                'password' => 'caller-secret',
                'port' => '443',
            ])->assertJson(['success' => false]);

            $this->assertSame([], $driver->received, "the connection test must not reach {$target}");
        }
    }

    public function test_admin_server_test_checks_the_host_name_as_well(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();

        $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'type' => self::RECORDING_TYPE,
            'address' => '192.168.10.20',
            'hostname' => '169.254.169.254',
            'username' => 'caller-user',
            'password' => 'caller-secret',
            'port' => '443',
        ])->assertJson(['success' => false]);

        $this->assertSame([], $driver->received, 'drivers that connect by host name must not reach a link-local service');
    }

    public function test_admin_server_test_never_connects_a_stored_server_to_a_link_local_service(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();
        $server = Server::create([
            'name' => 'Stored server', 'address' => '169.254.169.254', 'hostname' => '169.254.169.254', 'status' => 'active',
            'username' => 'stored-user', 'password' => 'stored-secret', 'type' => self::RECORDING_TYPE, 'port' => 443,
        ]);

        $this->performAdminAction('GET', self::TEST_ENDPOINT, ['server_id' => $server->id, 'type' => self::RECORDING_TYPE])
            ->assertJson(['success' => false]);

        $this->assertSame([], $driver->received, 'a stored server must not lead the connection test to a link-local service');
    }

    public function test_admin_server_test_checks_every_address_of_a_host_name(): void
    {
        $this->fakeOutgoingHttp();
        $driver = $this->registerRecordingServerType();

        foreach (['dual-stack.invalid', 'unresolved.invalid'] as $target) {
            $this->performAdminAction('GET', self::TEST_ENDPOINT, [
                'type' => self::RECORDING_TYPE,
                'address' => $target,
                'hostname' => $target,
                'username' => 'caller-user',
                'password' => 'caller-secret',
                'port' => '443',
            ])->assertJson(['success' => false]);

            $this->assertSame([], $driver->received, "every address of {$target} must be checked before the connection test");
        }
    }

    public function test_admin_server_test_stays_on_the_requested_host(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404),
            'https://192.0.2.10/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/']),
            'http://169.254.169.254/*' => Http::response('link-local answer'),
        ]);
        $driver = $this->registerRecordingServerType();
        $driver->fetchesTarget = true;

        $response = $this->performAdminAction('GET', self::TEST_ENDPOINT, [
            'type' => self::RECORDING_TYPE,
            'address' => '192.0.2.10',
            'hostname' => '192.0.2.10',
            'username' => 'caller-user',
            'password' => 'caller-secret',
            'port' => '443',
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

    private function createRecordedServer(): int
    {
        return Server::create([
            'name' => 'Test Server',
            'address' => 'panel.example.com',
            'hostname' => 'panel.example.com',
            'status' => 'active',
            'username' => 'stored-user',
            'password' => 'stored-secret',
            'type' => self::RECORDING_TYPE,
            'port' => 443,
        ])->id;
    }

    public static function savedTargetsNeverAllowed(): array
    {
        return [
            'link-local address' => ['address', '169.254.169.254'],
            'loopback host name' => ['hostname', 'localhost'],
            'host name with a loopback IPv6 address' => ['hostname', 'dual-stack.invalid'],
            'link-local address given as a URL' => ['address', 'http://169.254.169.254/latest'],
        ];
    }

    #[DataProvider('savedTargetsNeverAllowed')]
    public function test_admin_server_store_refuses_a_target_on_the_machine_itself_or_a_link_local_service(string $field, string $target): void
    {
        $this->registerRecordingServerType();

        $response = $this->performAdminAction('POST', self::API_URL, $this->recordedServerForm([$field => $target]));

        $response->assertStatus(422)->assertJsonValidationErrors([$field => __('provisioning.admin.servers.target_not_allowed')]);
        $this->assertSame(0, Server::count());
    }

    public function test_admin_server_store_accepts_a_private_network_a_url_and_an_empty_optional_address(): void
    {
        $this->registerRecordingServerType();
        $forms = [
            $this->recordedServerForm(['name' => 'Private', 'address' => '10.0.0.20', 'hostname' => '10.0.0.20']),
            $this->recordedServerForm(['name' => 'Url', 'address' => 'https://panel.example.com', 'hostname' => 'https://panel.example.com/']),
        ];
        foreach ($forms as $form) {
            $this->performAdminAction('POST', self::API_URL, $form)->assertStatus(302)->assertSessionHas('success');
        }
        $this->performAdminAction('POST', self::API_URL, [
            'name' => 'Registrar', 'address' => '', 'hostname' => 'registrar-account-id', 'status' => 'active',
            'username' => 'REGISTRAR_KEY', 'password' => 'REGISTRAR_SECRET', 'type' => 'domain',
        ])->assertStatus(302)->assertSessionHas('success');
        $this->performAdminAction('POST', self::API_URL, $this->recordedServerForm([
            'name' => 'Manual', 'address' => 'billing only', 'hostname' => 'billing only', 'type' => 'none',
        ]))->assertStatus(302)->assertSessionHas('success');

        $this->assertSame(['Private', 'Url', 'Registrar', 'Manual'], Server::orderBy('id')->pluck('name')->all());
    }

    public function test_admin_server_update_refuses_a_new_target_on_a_link_local_service(): void
    {
        $this->registerRecordingServerType();
        $id = $this->createRecordedServer();

        $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", $this->recordedServerForm(['address' => '169.254.169.254']));

        $response->assertStatus(422)->assertJsonValidationErrors(['address' => __('provisioning.admin.servers.target_not_allowed')]);
        $this->assertSame('panel.example.com', Server::find($id)->address);
    }

    public function test_admin_server_update_checks_the_target_again_when_the_type_changes(): void
    {
        $this->registerRecordingServerType();
        $id = Server::create($this->recordedServerForm(['address' => '169.254.169.254', 'type' => 'none']))->id;

        $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", $this->recordedServerForm(['address' => '169.254.169.254']));

        $response->assertStatus(422)->assertJsonValidationErrors(['address' => __('provisioning.admin.servers.target_not_allowed')]);
        $this->assertSame('none', Server::find($id)->type);
    }

    public function test_admin_server_update_keeps_a_server_saved_before_the_target_rules(): void
    {
        $this->registerRecordingServerType();
        $id = Server::create($this->recordedServerForm(['hostname' => 'legacy-name.invalid']))->id;

        $response = $this->performAdminAction('PUT', self::API_URL."/{$id}", $this->recordedServerForm(['name' => 'Renamed', 'hostname' => 'legacy-name.invalid']));

        $response->assertStatus(302)->assertSessionHas('success');
        $this->assertSame('Renamed', Server::find($id)->name);
    }

    public function test_admin_server_store_with_an_address_as_an_array_is_a_validation_error(): void
    {
        $this->registerRecordingServerType();

        $response = $this->performAdminAction('POST', self::API_URL, $this->recordedServerForm(['address' => ['169.254.169.254']]));

        $response->assertStatus(422)->assertJsonValidationErrors(['address']);
        $this->assertSame(0, Server::count());
    }

    private function recordedServerForm(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test Server',
            'address' => 'panel.example.com',
            'hostname' => 'panel.example.com',
            'status' => 'active',
            'username' => 'stored-user',
            'password' => 'stored-secret',
            'type' => self::RECORDING_TYPE,
            'port' => 443,
        ], $overrides);
    }

    private function registerRecordingServerType(): RecordingServerType
    {
        $driver = new RecordingServerType;
        app('extension')->addProductType(new RecordingProductType($driver));

        return $driver;
    }
}
