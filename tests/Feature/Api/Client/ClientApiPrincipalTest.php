<?php

namespace Tests\Feature\Api\Client;

use App\Http\Middleware\AuthorizeClientApi;
use App\Http\Middleware\EnsureClientApiPrincipal;
use App\Http\Middleware\EnsurePermissionIsDeclared;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\UseGuard;
use Tests\TestCase;

class ClientApiPrincipalTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSAL = ['message' => ''];

    /** @var list<array<string, mixed>> */
    private array $refusals = [];

    /** @var list<array<string, mixed>> */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Declared the way an extension does it: its own group.
        Route::middleware(['api', 'auth:sanctum', 'abilities:client-api'])->prefix('api/client/probe')->name('api.client.probe.')->group(function () {
            Route::get('open', fn () => response()->json(['ok' => true]))->name('open');
            Route::post('open', fn () => response()->json(['ok' => true]))->name('write');
            Route::get('services/{service}', fn (Service $service) => response()->json(['id' => $service->id]))->name('service');
        });
        Route::middleware('api')->get('api/client/probe/public', fn () => response()->json(['ok' => true]));
        Route::middleware(['web', 'auth:web'])->get('api/client/probe/account', fn () => response()->json(['ok' => true]));
        Route::middleware('auth:sanctum')->get('api/client/probe/ungrouped', fn () => response()->json(['ok' => true]));
        Route::middleware(['auth:sanctum', UseGuard::class.':web'])->get('api/client/probe/switched', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', 'auth:sanctum', AuthorizeClientApi::class])->get('probe/customer', fn () => response()->json(['ok' => true]));

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            if ($event->message === 'Client API request refused') {
                $this->refusals[] = ['level' => $event->level] + $event->context;
            } elseif ($event->message === EnsureClientApiPrincipal::SESSION_WARNING) {
                $this->sessions[] = ['level' => $event->level] + $event->context;
            }
        });
    }

    public function test_extension_route_accepts_the_key_of_an_active_customer(): void
    {
        $customer = Customer::factory()->create();

        $this->withKey($customer)->getJson('/api/client/probe/open')->assertOk()->assertExactJson(['ok' => true]);
        $this->withKey($customer)->postJson('/api/client/probe/open')->assertOk();
        $this->assertSame([[], []], [$this->refusals, $this->sessions]);
    }

    public function test_extension_route_refuses_a_banned_customer_by_key_and_by_session(): void
    {
        $customer = $this->banned();

        $this->assertRefused($this->withKey($customer)->getJson('/api/client/probe/open'), 'banned');
        $this->assertRefused($this->withSessionOf($customer)->getJson('/api/client/probe/open'), 'banned');
        $this->assertSame([], $this->sessions);
    }

    public function test_extension_route_refuses_a_suspended_customer_by_key_and_by_session(): void
    {
        $customer = $this->suspended();

        $this->assertRefused($this->withKey($customer)->getJson('/api/client/probe/open'), 'suspended');
        $this->assertRefused($this->withSessionOf($customer)->getJson('/api/client/probe/open'), 'suspended');
        $this->assertSame([], $this->sessions);
    }

    public function test_extension_route_refuses_a_team_account_by_key_and_by_session(): void
    {
        $admin = Admin::factory()->create();

        $this->assertRefused($this->withKey($admin, ['*'])->getJson('/api/client/probe/open'), 'not_a_customer');
        $this->assertRefused($this->withSessionOf($admin, 'admin')->getJson('/api/client/probe/open'), 'not_a_customer');
        $this->assertSame([], $this->sessions);
    }

    public function test_extension_route_gives_a_refused_account_the_same_answer_whether_the_object_exists_or_not(): void
    {
        $service = $this->createServiceModel(Customer::factory()->create()->id);
        $path = '/api/client/probe/services/';
        $accounts = ['banned' => $this->banned(), 'suspended' => $this->suspended(), 'not_a_customer' => Admin::factory()->create()];

        foreach ($accounts as $reason => $account) {
            $this->assertRefused($this->withKey($account, ['*'])->getJson($path.$service->getRouteKey()), $reason);
            $this->assertRefused($this->withKey($account, ['*'])->getJson($path.'999999'), $reason);
        }
        $this->withKey(Customer::factory()->create())->getJson($path.$service->getRouteKey())->assertOk();
        $this->withKey(Customer::factory()->create())->getJson($path.'999999')->assertNotFound();
    }

    public function test_customer_session_on_an_extension_route_passes_and_is_reported_once_a_day_for_each_route(): void
    {
        $this->freezeTime();
        $customer = Customer::factory()->create();
        $this->withSessionOf($customer);

        $this->getJson('/api/client/probe/open')->assertOk()->assertExactJson(['ok' => true]);
        $this->getJson('/api/client/probe/open?email='.$customer->email)->assertOk();
        $this->assertSame([[
            'level' => 'warning',
            'method' => 'GET',
            'route' => 'api/client/probe/open',
            'action' => 'Closure',
        ]], $this->sessions);

        $this->postJson('/api/client/probe/open')->assertOk();
        $this->assertSame(['GET', 'POST'], array_column($this->sessions, 'method'));

        $this->travel(25)->hours();
        $this->getJson('/api/client/probe/open')->assertOk();
        $this->assertCount(3, $this->sessions);
        $this->assertSame([], $this->refusals);
    }

    public function test_public_extension_route_stays_public(): void
    {
        $this->getJson('/api/client/probe/public')->assertOk()->assertExactJson(['ok' => true]);
        $this->withKey($this->banned())->getJson('/api/client/probe/public')->assertOk();
        $this->withSessionOf($this->banned())->getJson('/api/client/probe/public')->assertOk();
        $this->assertSame([[], []], [$this->refusals, $this->sessions]);
    }

    public function test_route_that_names_another_guard_keeps_its_own_rule(): void
    {
        $this->getJson('/api/client/probe/account')->assertUnauthorized();
        $this->withSessionOf(Customer::factory()->create())->getJson('/api/client/probe/account')->assertOk();
        $this->assertSame([[], []], [$this->refusals, $this->sessions]);
    }

    public function test_account_rule_follows_the_path_and_the_api_guard(): void
    {
        $admin = Admin::factory()->create();

        foreach (['/api/client/probe/ungrouped', '/api/client/probe/switched', '/api/%63lient/probe/open'] as $path) {
            $this->assertRefused($this->withKey($admin, ['*'])->getJson($path), 'not_a_customer');
        }
        $this->withKey(Customer::factory()->create())->getJson('/api/client/probe/ungrouped')->assertOk();
    }

    public function test_account_check_is_added_once_to_a_route_that_serves_several_requests(): void
    {
        $customer = Customer::factory()->create();

        $this->withKey($customer)->getJson('/api/client/probe/open')->assertOk();
        $this->withKey($customer)->getJson('/api/client/probe/open')->assertOk();

        $this->assertCount(1, array_keys(Route::current()->middleware(), EnsureClientApiPrincipal::class, true));
    }

    public function test_core_public_routes_answer_whatever_the_account(): void
    {
        foreach ([null, $this->banned(), Admin::factory()->create()] as $account) {
            $request = $account ? $this->withKey($account, ['*']) : $this;
            $request->postJson('/api/client/auth/login', [])->assertUnprocessable();
            $request->postJson('/api/client/auth/forgot-password', [])->assertUnprocessable();
        }
        $this->assertSame([[], []], [$this->refusals, $this->sessions]);
    }

    public function test_core_routes_refuse_a_customer_session_and_do_not_report_it(): void
    {
        $this->withSessionOf(Customer::factory()->create());

        $this->assertRefused($this->getJson('/api/client/profile'), 'session_principal');
        $this->postJson('/api/client/auth/2fa/verify')->assertUnauthorized()->assertExactJson(['error' => __('auth.unauthenticated')]);
        $this->assertSame(['session_principal'], array_column($this->refusals, 'reason'));
        $this->assertSame([], $this->sessions);
    }

    public function test_core_routes_give_a_refused_account_the_same_answer_whether_the_object_exists_or_not(): void
    {
        $banned = $this->banned();
        $invoice = Invoice::factory()->create(['customer_id' => $banned->id, 'status' => Invoice::STATUS_PENDING]);

        foreach ([$invoice->getRouteKey(), '999999'] as $key) {
            $this->assertRefused($this->withKey($banned)->getJson('/api/client/invoices/'.$key), 'banned');
            $this->assertRefused($this->withKey(Admin::factory()->create(), ['*'])->getJson('/api/client/invoices/'.$key), 'not_a_customer');
            $this->assertRefused($this->withSessionOf(Customer::factory()->create())->getJson('/api/client/invoices/'.$key), 'session_principal');
        }
    }

    public function test_every_authenticated_core_route_carries_the_core_account_rule(): void
    {
        $core = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/client/') && $route->getAction(EnsurePermissionIsDeclared::CORE) === true);
        $authenticated = $core->filter(fn ($route) => in_array('auth:sanctum', $route->gatherMiddleware(), true));

        $this->assertNotEmpty($authenticated);
        $this->assertSame(['login', 'register', 'forgot-password', 'reset-password'], $core->diffKeys($authenticated)->map(fn ($route) => basename($route->uri()))->values()->all());
        $this->assertSame([], $authenticated->reject(fn ($route) => in_array(AuthorizeClientApi::class, $route->gatherMiddleware(), true))->map->uri()->values()->all());
    }

    public function test_core_account_rule_keeps_its_answers_when_used_alone(): void
    {
        $this->assertRefused($this->withKey(Admin::factory()->create(), ['*'])->getJson('/probe/customer'), 'not_a_customer');
        $this->assertRefused($this->withKey($this->banned())->getJson('/probe/customer'), 'banned');
        $this->assertRefused($this->withKey($this->suspended())->getJson('/probe/customer'), 'suspended');
        $this->assertRefused($this->withSessionOf($this->banned())->getJson('/probe/customer'), 'session_principal');
        $this->withKey(Customer::factory()->create())->getJson('/probe/customer')->assertOk();
    }

    private function banned(): Customer
    {
        $customer = Customer::factory()->create();
        $customer->ban('reason', false, false, $this->createAdminModel());

        return $customer->fresh();
    }

    private function suspended(): Customer
    {
        $customer = Customer::factory()->create();
        $customer->suspend('reason', false, false, $this->createAdminModel());

        return $customer->fresh();
    }

    /**
     * @param  list<string>  $abilities
     */
    private function withKey(Admin|Customer $account, array $abilities = ['client-api']): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($account->createToken('probe', $abilities)->plainTextToken);
    }

    private function withSessionOf(Admin|Customer $account, string $guard = 'web'): static
    {
        $this->flushHeaders()->app['auth']->forgetGuards();

        return $this->actingAs($account, $guard);
    }

    private function assertRefused(TestResponse $response, string $reason): void
    {
        $response->assertForbidden()->assertExactJson(self::REFUSAL);
        $this->assertSame([$reason], array_column($this->refusals, 'reason'));
        $this->refusals = [];
    }
}
