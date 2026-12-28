<?php

namespace Tests\Feature\Architecture;

use App\Http\Middleware\ReportApiCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\ApiExtensionServiceProvider;
use Tests\Fixtures\ApiWithoutCredentialsServiceProvider;
use Tests\TestCase;

class ExtensionApiCredentialsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    /** @var list<string> */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->messages[] = $event->message.json_encode($event->context);
            if ($event->message === ReportApiCredentials::RETURNED) {
                $this->reports[] = ['level' => $event->level] + $event->context;
            }
        });
        $this->app->register(ApiExtensionServiceProvider::class);
        $this->app->register(ApiWithoutCredentialsServiceProvider::class);
    }

    #[TestWith(['api/application/probe-declared/show'])]
    #[TestWith(['api/client/probe-declared/ungrouped'])]
    #[TestWith(['probe-declared/elsewhere'])]
    public function test_every_api_route_of_an_extension_that_declares_it_answers_without_credentials(string $path): void
    {
        $this->getJson('/'.$path)->assertOk()->assertExactJson(['name' => 'vm-12', 'disks' => [['size' => 20]], 'password_expires' => false]);
        $this->assertSame([], $this->reports);
    }

    public function test_the_declaration_leaves_the_pages_and_the_routes_that_opted_out_as_they_are(): void
    {
        $this->getJson('/probe-declared/page')->assertOk()->assertExactJson(ApiExtensionServiceProvider::ANSWER);
        $this->getJson('/api/application/probe-declared/key')->assertOk()->assertExactJson(ApiExtensionServiceProvider::ANSWER);
        $this->assertSame([], $this->reports);
    }

    #[TestWith(['api/application/probe-silent/show'])]
    #[TestWith(['api/client/probe-silent/ungrouped'])]
    #[TestWith(['probe-silent/elsewhere'])]
    public function test_an_extension_that_declares_nothing_answers_as_before_and_is_named_in_the_log(string $path): void
    {
        $this->getJson('/'.$path)->assertOk()->assertExactJson(ApiExtensionServiceProvider::ANSWER);

        $this->assertSame([['level' => 'warning', 'method' => 'GET', 'route' => $path, 'fields' => ['access_token', 'password']]], $this->reports);
        $this->assertStringNotContainsString('kept-out', implode('', $this->messages));
    }

    public function test_a_route_is_named_once_a_day_for_each_verb(): void
    {
        foreach (['getJson', 'getJson', 'postJson'] as $call) {
            $this->{$call}('/api/application/probe-silent/show')->assertOk();
        }
        $this->assertSame(['GET', 'POST'], array_column($this->reports, 'method'));

        $this->travel(25)->hours();
        $this->getJson('/api/application/probe-silent/show')->assertOk();
        $this->assertCount(3, $this->reports);
    }

    public function test_nothing_is_reported_without_a_returned_credential(): void
    {
        $this->getJson('/api/application/probe-silent/plain')->assertOk();
        $this->getJson('/api/application/probe-silent/refused')->assertForbidden();
        $this->getJson('/api/application/probe-silent/key')->assertOk();
        $this->getJson('/probe-silent/page')->assertOk();

        $this->assertSame([], $this->reports);
    }
}
