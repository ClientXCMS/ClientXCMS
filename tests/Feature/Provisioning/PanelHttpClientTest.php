<?php

namespace Tests\Feature\Provisioning;

use App\Models\Admin\Permission;
use App\Models\Provisioning\Server;
use App\Services\Core\LocaleService;
use App\Services\Provisioning\PanelHttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Fixtures\PanelServerType;
use Tests\Fixtures\RecordingProductType;
use Tests\Support\FakesHostResolution;
use Tests\TestCase;

class PanelHttpClientTest extends TestCase
{
    use FakesHostResolution;
    use RefreshDatabase;

    private const KEY = Server::UNVERIFIED_CERTIFICATE_METADATA_KEY;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
        $this->fakeHostResolution([
            'panel.example.com' => ['192.0.2.22', '2001:db8::22'],
            'private.example.com' => ['10.0.0.8'],
            'loopback.example.com' => ['192.0.2.23', '127.0.0.1'],
        ]);
        app('extension')->addProductType(new RecordingProductType(new PanelServerType));
    }

    public function test_the_certificate_is_verified_and_the_request_is_bounded(): void
    {
        $this->answer();

        PanelHttpClient::for($this->server())->get('https://panel.example.com:8006/api');

        $this->assertTrue($this->sent['verify']);
        $this->assertFalse($this->sent['allow_redirects']);
        $this->assertSame([PanelHttpClient::CONNECT_TIMEOUT, PanelHttpClient::TIMEOUT], [$this->sent['connect_timeout'], $this->sent['timeout']]);
        $this->assertSame(['panel.example.com:8006:192.0.2.22,2001:db8::22'], $this->sent['curl'][CURLOPT_RESOLVE]);
    }

    public function test_a_redirection_is_returned_and_not_followed(): void
    {
        $this->answer(302, ['Location' => 'https://private.example.com/']);

        $this->assertSame(302, PanelHttpClient::for($this->server())->get('https://panel.example.com/')->status());
        Http::assertSentCount(1);
    }

    public function test_the_choice_belongs_to_the_server_and_not_to_the_module(): void
    {
        $this->answer();
        $server = $this->server();

        PanelHttpClient::for($server)->withoutVerifying()->get('https://panel.example.com/');
        $this->assertTrue($this->sent['verify']);

        $server->acceptUnverifiedCertificate(true);
        PanelHttpClient::for($server)->get('https://panel.example.com/');
        $this->assertFalse($this->sent['verify']);

        PanelHttpClient::for($this->server('other'))->get('https://panel.example.com/');
        $this->assertTrue($this->sent['verify']);
    }

    #[DataProvider('refusedTargets')]
    public function test_a_target_that_is_not_allowed_is_never_reached(string $url): void
    {
        $this->answer();

        try {
            PanelHttpClient::for($this->server())->get($url);
            $this->fail('the target was reached');
        } catch (ConnectionException $e) {
            $this->assertSame(__('provisioning.admin.servers.target_not_allowed'), $e->getMessage());
        }
        $this->assertSame([], $this->sent);
    }

    public static function refusedTargets(): array
    {
        return [
            'one of the addresses is the machine itself' => ['https://loopback.example.com/'],
            'an address of the machine itself' => ['https://127.0.0.1:8006/'],
            'an IPv6 address of the machine itself' => ['https://[::1]/'],
            'a link-local address' => ['http://169.254.169.254/'],
            'a name without address' => ['https://unknown.example.com/'],
        ];
    }

    public function test_a_private_network_is_reached_and_a_reserved_address_only_on_the_choice_saved_for_the_server(): void
    {
        $this->answer();
        PanelHttpClient::for($this->server())->get('https://private.example.com/');
        $this->assertSame(['private.example.com:443:10.0.0.8'], $this->sent['curl'][CURLOPT_RESOLVE]);

        $server = $this->server('local');
        $server->attachMetadata(Server::RESERVED_ADDRESS_METADATA_KEY, '1');
        $this->assertTrue(PanelHttpClient::for($server)->get('https://127.0.0.1:8006/')->successful());
        $this->assertSame([], $this->sent['curl'][CURLOPT_RESOLVE]);
    }

    public function test_a_certificate_that_is_not_verified_names_the_setting_of_the_server(): void
    {
        Http::allowStrayRequests();
        $message = function (int $errno) {
            $refused = fn (RequestInterface $request) => Create::rejectionFor(new ConnectException('cURL error '.$errno, $request, null, ['errno' => $errno, 'error' => 'self-signed certificate']));
            try {
                PanelHttpClient::for($this->server('panel '.$errno))->setHandler($refused)->get('https://panel.example.com/');
            } catch (ConnectionException $e) {
                return $e->getMessage();
            }
        };

        $this->assertSame(__('provisioning.admin.servers.certificate_not_verified', ['reason' => 'self-signed certificate']), $message(CURLE_SSL_CACERT));
        $this->assertSame('cURL error '.CURLE_OPERATION_TIMEDOUT, $message(CURLE_OPERATION_TIMEDOUT));
    }

    public function test_the_connection_test_follows_the_saved_choice_then_the_one_of_the_form(): void
    {
        $this->answer();
        $server = $this->server();
        $server->acceptUnverifiedCertificate(true);

        $this->submitTest(['server_id' => $server->id])->assertJson(['success' => true]);
        $this->assertFalse($this->sent['verify'], 'saved choice');
        $this->submitTest(['server_id' => $server->id, self::KEY => '0'])->assertJson(['success' => true]);
        $this->assertTrue($this->sent['verify'], 'choice of the form');
        $this->submitTest([self::KEY => '1'])->assertJson(['success' => true]);
        $this->assertFalse($this->sent['verify'], 'server not saved yet');
        $this->assertTrue($server->fresh()->acceptsUnverifiedCertificate(), 'a test saves nothing');
    }

    public function test_the_server_page_shows_and_saves_the_choice(): void
    {
        $this->withoutVite();
        $url = 'admin/servers';
        $this->performAdminAction('POST', $url, $this->form(['name' => 'Created', self::KEY => '1']))->assertRedirect();
        $server = Server::where('name', 'Created')->sole();
        $this->assertTrue($server->acceptsUnverifiedCertificate());

        $box = fn (string $html) => preg_match('/<input type="checkbox"[^>]*name="'.self::KEY.'"[^>]*>/s', $html, $match) ? str_contains($match[0], ' checked') : null;
        $page = $this->performAdminAction('GET', $url.'/'.$server->id)->assertOk()->assertSee(__('provisioning.admin.servers.accept_unverified_certificate'));
        $this->assertTrue($box($page->getContent()));

        $this->performAdminAction('PUT', $url.'/'.$server->id, $this->form(['name' => 'Renamed']));
        $this->assertSame(['Renamed', true], [$server->fresh()->name, $server->fresh()->acceptsUnverifiedCertificate()], 'a form without the field changes nothing');
        $this->performAdminAction('PUT', $url.'/'.$server->id, $this->form(['name' => 'Renamed', self::KEY => 'maybe']))->assertUnprocessable();
        $this->performAdminAction('PUT', $url.'/'.$server->id, $this->form(['name' => 'Renamed', self::KEY => '1']), [Permission::MANAGE_CUSTOMERS])->assertForbidden();
        $this->performAdminAction('PUT', $url.'/'.$server->id, $this->form(['name' => 'Renamed', self::KEY => '0']));
        $this->assertFalse($server->fresh()->acceptsUnverifiedCertificate());
        $this->assertFalse($box($this->performAdminAction('GET', $url.'/'.$server->id)->getContent()));
    }

    public function test_the_api_saves_the_choice_and_follows_it_in_a_connection_test(): void
    {
        $this->answer();
        $this->performAction('POST', 'api/application/servers', ['servers:store'], $this->form(['name' => 'By API', self::KEY => true]))->assertCreated();
        $server = Server::where('name', 'By API')->sole();
        $this->assertTrue($server->acceptsUnverifiedCertificate());

        $this->app['auth']->forgetGuards();
        $this->performAction('POST', 'api/application/servers/test', ['servers:test'], $this->form(['server_id' => $server->id]))->assertJson(['success' => true]);
        $this->assertFalse($this->sent['verify']);

        $this->app['auth']->forgetGuards();
        $this->performAction('PUT', 'api/application/servers/'.$server->id, ['servers:update'], $this->form(['name' => 'By API', self::KEY => false]))->assertOk();
        $this->assertFalse($server->fresh()->acceptsUnverifiedCertificate());
    }

    public function test_a_choice_never_made_stays_unset_when_the_server_is_saved(): void
    {
        $server = $this->server();

        $this->performAdminAction('PUT', 'admin/servers/'.$server->id, $this->form(['name' => 'Saved', self::KEY => '0']))->assertRedirect();

        $this->assertSame('Saved', $server->fresh()->name);
        $this->assertNull($server->fresh()->getMetadata(self::KEY));
    }

    private function answer(int $status = 200, array $headers = []): void
    {
        Http::fake(function ($request, array $options) use ($status, $headers) {
            $this->sent = $options;

            return Http::response('{}', $status, $headers);
        });
    }

    private function submitTest(array $input = [])
    {
        return $this->performAdminAction('GET', 'admin/testservers?'.http_build_query($this->form($input)));
    }

    private function form(array $input = []): array
    {
        return $input + ['type' => PanelServerType::UUID, 'address' => 'panel.example.com', 'hostname' => 'panel.example.com', 'port' => 443, 'username' => 'user', 'password' => 'secret', 'status' => 'active'];
    }

    private function server(string $name = 'panel'): Server
    {
        return Server::create($this->form(['name' => $name]));
    }
}
