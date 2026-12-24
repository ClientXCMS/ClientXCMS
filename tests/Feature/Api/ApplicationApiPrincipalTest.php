<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\AuthorizeApplicationApi;
use App\Http\Middleware\EnsureApplicationApiPrincipal;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Provisioning\Server;
use App\Models\Store\Pricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\InlineMiddlewareController;
use Tests\Fixtures\UseGuard;
use Tests\TestCase;

class ApplicationApiPrincipalTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSAL = ['message' => ''];

    /** @var list<array<string, mixed>> */
    private array $refusals = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Declared the way an extension does it: its own group.
        Route::middleware(['api', 'auth:sanctum'])->prefix('api/application/probe')->name('api.application.probe.')->group(function () {
            Route::get('open', fn () => response()->json(['ok' => true]))->name('open');
            Route::post('open', fn () => response()->json(['ok' => true]))->name('write');
            Route::get('inline', InlineMiddlewareController::class)->name('inline');
            Route::get('scoped', fn () => response()->json(['ok' => true]))->middleware('ability:probe:read,*')->name('scoped');
            Route::get('strict', fn () => response()->json(['ok' => true]))->middleware('abilities:probe:read')->name('strict');
            Route::get('unnamed', fn () => response()->json(['ok' => true]))->middleware('abilities')->name('unnamed');
            Route::get('unscoped', fn () => response()->json(['ok' => true]))->middleware('ability:probe:read')->withoutMiddleware('ability:probe:read')->name('unscoped');
            Route::get('servers/{server}', fn (Server $server) => response()->json(['id' => $server->id]))->middleware('ability:probe:read,*')->name('server');
        });
        Route::middleware('web')->get('api/application/probe/public', fn () => response()->json(['ok' => true]));
        Route::middleware(['web', 'auth:web'])->get('api/application/probe/account', fn () => response()->json(['ok' => true]));
        Route::middleware('auth:sanctum')->get('api/application/probe/ungrouped', fn () => response()->json(['ok' => true]));
        Route::middleware(['auth:sanctum', UseGuard::class.':web'])->get('api/application/probe/switched', fn () => response()->json(['ok' => true]));
        Route::middleware(UseGuard::class.':sanctum')->get('api/application/probe/optional', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', 'auth:sanctum'])->get('api/client/probe', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', 'auth:sanctum', AuthorizeApplicationApi::class])->get('probe/team', fn () => response()->json(['ok' => true]));

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            if ($event->message === 'Application API request refused') {
                $this->refusals[] = ['level' => $event->level] + $event->context;
            }
        });
    }

    public function test_extension_route_accepts_an_active_staff_key(): void
    {
        $admin = Admin::factory()->create();

        $this->withKey($admin, ['unrelated'])->getJson('/api/application/probe/open')->assertOk()->assertExactJson(['ok' => true]);
        $this->withKey($admin, ['unrelated'])->postJson('/api/application/probe/open')->assertOk();
        $this->withKey($admin, ['probe:read'])->getJson('/api/application/probe/scoped')->assertOk();
        $this->assertSame([], $this->refusals);
    }

    public function test_extension_route_refuses_a_customer_session(): void
    {
        $this->actingAs(Customer::factory()->create(), 'web');

        $this->assertRefused($this->getJson('/api/application/probe/open'), 'session_principal');
        $this->assertRefused($this->getJson('/api/application/probe/scoped'), 'session_principal');
    }

    public function test_extension_route_refuses_a_staff_session(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin');

        $this->assertRefused($this->getJson('/api/application/probe/open'), 'session_principal');
        $this->assertRefused($this->getJson('/api/application/probe/scoped'), 'session_principal');
    }

    public function test_extension_route_refuses_an_expired_staff_account(): void
    {
        $admin = Admin::factory()->create(['expires_at' => now()->subDay()]);

        $this->assertRefused($this->withKey($admin, ['*'])->getJson('/api/application/probe/open'), 'not_an_active_admin');
    }

    public function test_extension_route_refuses_a_staff_account_without_role(): void
    {
        $admin = Admin::factory()->create();
        $admin->forceFill(['role_id' => 999999])->save();

        $this->assertRefused($this->withKey($admin, ['*'])->getJson('/api/application/probe/open'), 'not_an_active_admin');
    }

    public function test_extension_route_without_ability_refuses_a_customer_key(): void
    {
        $customer = Customer::factory()->create();

        $this->assertRefused($this->withKey($customer, ['client-api'])->getJson('/api/application/probe/open'), 'not_a_team_member');
        $this->assertRefused($this->withKey($customer, ['probe:read'])->getJson('/api/application/probe/open'), 'not_a_team_member');
        $this->assertRefused($this->withKey($customer, ['client-api'])->postJson('/api/application/probe/open'), 'not_a_team_member');
        $this->assertRefused($this->withKey($customer, ['client-api'])->getJson('/api/application/probe/inline'), 'not_a_team_member');
    }

    public function test_route_without_a_named_ability_is_for_the_team(): void
    {
        $customer = Customer::factory()->create();

        $this->assertRefused($this->withKey($customer, ['client-api'])->getJson('/api/application/probe/unnamed'), 'not_a_team_member');
        $this->assertRefused($this->withKey($customer, ['probe:read'])->getJson('/api/application/probe/unscoped'), 'not_a_team_member');
        $this->withKey(Admin::factory()->create(), ['unrelated'])->getJson('/api/application/probe/unnamed')->assertOk();
    }

    public function test_extension_route_with_an_ability_accepts_the_customer_key_that_carries_it(): void
    {
        $customer = Customer::factory()->create();

        $this->withKey($customer, ['probe:read'])->getJson('/api/application/probe/scoped')->assertOk()->assertExactJson(['ok' => true]);
        $this->withKey($customer, ['probe:read'])->getJson('/api/application/probe/strict')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame([], $this->refusals);
        $this->withKey($customer, ['client-api'])->getJson('/api/application/probe/scoped')->assertForbidden();
        $this->assertSame(['missing_ability'], array_column($this->refusals, 'reason'));
    }

    public function test_extension_route_refuses_a_customer_key_without_restriction(): void
    {
        $customer = Customer::factory()->create();

        $this->assertRefused($this->withKey($customer, ['*'])->getJson('/api/application/probe/scoped'), 'not_a_team_member');
        $this->assertRefused($this->withKey($customer, ['probe:read', '*'])->getJson('/api/application/probe/scoped'), 'not_a_team_member');
    }

    public function test_account_rule_applies_before_model_binding(): void
    {
        $this->actingAs(Customer::factory()->create(), 'web');

        $this->assertRefused($this->getJson('/api/application/probe/servers/999999'), 'session_principal');
    }

    public function test_refusals_are_counted_by_the_rate_limit(): void
    {
        $this->actingAs(Customer::factory()->create(), 'web');

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/application/probe/open')->assertForbidden();
        }

        $this->getJson('/api/application/probe/open')->assertTooManyRequests();
    }

    public function test_public_route_under_the_prefix_stays_public(): void
    {
        $this->getJson('/api/application/probe/public')->assertOk()->assertExactJson(['ok' => true]);

        $this->actingAs(Customer::factory()->create(), 'web');
        $this->getJson('/api/application/probe/public')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame([], $this->refusals);
    }

    public function test_route_that_names_another_guard_keeps_its_own_rule(): void
    {
        $this->getJson('/api/application/probe/account')->assertUnauthorized();

        $this->actingAs(Customer::factory()->create(), 'web');
        $this->getJson('/api/application/probe/account')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame([], $this->refusals);
    }

    public function test_route_declared_outside_the_api_group_is_covered(): void
    {
        $this->assertRefused($this->withKey(Customer::factory()->create(), ['client-api'])->getJson('/api/application/probe/ungrouped'), 'not_a_team_member');
        $this->withKey(Admin::factory()->create(), ['unrelated'])->getJson('/api/application/probe/ungrouped')->assertOk();
    }

    public function test_encoded_path_follows_the_same_rule(): void
    {
        $this->actingAs(Customer::factory()->create(), 'web');

        $this->assertRefused($this->getJson('/api/%61pplication/probe/open'), 'session_principal');
    }

    public function test_routes_of_another_api_are_left_alone(): void
    {
        $this->withKey(Customer::factory()->create(), ['client-api'])->getJson('/api/client/probe')->assertOk();
        $this->assertSame([], $this->refusals);
    }

    public function test_core_routes_keep_their_role_permission_check(): void
    {
        $admin = $this->createAdminWithPermissions([Permission::SHOW_CUSTOMERS]);

        $this->withKey($admin, ['customers:index', 'servers:index'])->getJson('/api/application/customers')->assertOk();
        $this->assertSame([], $this->refusals);
        $this->assertRefused($this->withKey($admin, ['customers:index', 'servers:index'])->getJson('/api/application/servers'), 'missing_permission');
    }

    public function test_core_routes_refuse_a_customer_key_that_carries_their_ability(): void
    {
        $customer = Customer::factory()->create();

        $this->assertRefused($this->withKey($customer, ['servers:index'])->getJson('/api/application/servers'), 'not_a_team_member');
    }

    public function test_core_routes_refuse_an_expired_staff_account_and_a_session(): void
    {
        $expired = Admin::factory()->create(['expires_at' => now()->subDay()]);

        $this->assertRefused($this->withKey($expired, ['servers:index'])->getJson('/api/application/servers'), 'not_an_active_admin');

        $this->flushHeaders()->app['auth']->forgetGuards();
        $this->actingAs(Admin::factory()->create(), 'admin');
        $this->assertRefused($this->getJson('/api/application/servers'), 'session_principal');
    }

    public function test_core_account_and_permission_rules_apply_before_model_binding(): void
    {
        $admin = $this->createAdminWithPermissions([Permission::SHOW_CUSTOMERS]);

        $this->assertRefused($this->withKey(Customer::factory()->create(), ['customers:show'])->getJson('/api/application/customers/999999'), 'not_a_team_member');
        $this->assertRefused($this->withKey($admin, ['servers:show'])->getJson('/api/application/servers/999999'), 'missing_permission');
        $this->withKey($admin, ['customers:show'])->getJson('/api/application/customers/999999')->assertNotFound();
    }

    public function test_core_route_check_keeps_its_account_rules_when_used_alone(): void
    {
        $roleless = Admin::factory()->create();
        $roleless->forceFill(['role_id' => 999999])->save();

        $this->assertRefused($this->withKey(Customer::factory()->create(), ['client-api'])->getJson('/probe/team'), 'not_a_team_member');
        $this->assertRefused($this->withKey(Admin::factory()->create(['expires_at' => now()->subDay()]), ['*'])->getJson('/probe/team'), 'not_an_active_admin');
        $this->assertRefused($this->withKey($roleless, ['*'])->getJson('/probe/team'), 'not_an_active_admin');
        $this->assertRefused($this->withKey(Admin::factory()->create(), ['*'])->getJson('/probe/team'), 'missing_permission');

        $this->flushHeaders()->app['auth']->forgetGuards();
        $this->actingAs(Admin::factory()->create(), 'admin');
        $this->assertRefused($this->getJson('/probe/team'), 'session_principal');
    }

    public function test_account_check_follows_the_api_guard_when_the_default_guard_changes(): void
    {
        $customer = Customer::factory()->create();

        $response = $this->withKey($customer, ['client-api'])->getJson('/api/application/probe/switched');
        $this->assertSame([Customer::class], array_column($this->refusals, 'principal'));
        $this->assertRefused($response, 'not_a_team_member');
        $this->withKey(Admin::factory()->create(), ['unrelated'])->getJson('/api/application/probe/switched')->assertOk();
    }

    public function test_route_with_optional_authentication_stays_open(): void
    {
        $this->getJson('/api/application/probe/optional')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame([], $this->refusals);
    }

    public function test_account_check_is_added_once_to_a_route_that_serves_several_requests(): void
    {
        $admin = Admin::factory()->create();

        $this->withKey($admin, ['unrelated'])->getJson('/api/application/probe/open')->assertOk();
        $this->withKey($admin, ['unrelated'])->getJson('/api/application/probe/open')->assertOk();

        $this->assertCount(1, array_keys(Route::current()->middleware(), EnsureApplicationApiPrincipal::class, true));
    }

    public function test_a_refusal_is_logged_once_with_its_context_and_without_the_key(): void
    {
        $customer = Customer::factory()->create();
        $key = $customer->createToken('probe', ['client-api']);
        $token = $key->plainTextToken;

        $this->withToken($token)->getJson('/api/application/probe/open')->assertForbidden();

        $this->assertCount(1, $this->refusals);
        $this->assertSame([
            'level' => 'warning',
            'reason' => 'not_a_team_member',
            'route' => 'api.application.probe.open',
            'method' => 'GET',
            'ip' => '127.0.0.1',
            'principal' => Customer::class,
            'principal_id' => $customer->id,
            'key_id' => $key->accessToken->id,
        ], $this->refusals[0]);
        $this->assertStringNotContainsString($token, json_encode($this->refusals));
    }

    public function test_a_key_without_the_ability_of_the_route_is_logged_like_any_other_refusal(): void
    {
        $admin = $this->createAdminWithPermissions([Permission::SHOW_CUSTOMERS, Permission::MANAGE_PRODUCTS]);
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $pricing = Pricing::where('related_type', 'service')->where('related_id', $service->id)->firstOrFail();
        $requests = [
            ['GET', '/api/application/customers', ['servers:index'], 'missing_ability', 'api.application.customers.index'],
            ['GET', '/api/application/probe/scoped', ['unrelated'], 'missing_ability', 'api.application.probe.scoped'],
            ['GET', '/api/application/probe/strict', ['unrelated'], 'missing_ability', 'api.application.probe.strict'],
            ['GET', '/api/application/customers?include=invoices', ['customers:index'], 'related_resource', 'api.application.customers.index'],
            ['DELETE', "/api/application/pricings/{$pricing->id}", ['pricings:delete'], 'related_resource', 'api.application.pricings.delete'],
        ];

        foreach ($requests as [$method, $url, $abilities, $reason, $route]) {
            $this->app['auth']->forgetGuards();
            $key = $admin->createToken('probe', $abilities);

            $this->withToken($key->plainTextToken)->json($method, $url)->assertForbidden();

            $this->assertSame([[
                'level' => 'warning',
                'reason' => $reason,
                'route' => $route,
                'method' => $method,
                'ip' => '127.0.0.1',
                'principal' => Admin::class,
                'principal_id' => $admin->id,
                'key_id' => $key->accessToken->id,
            ]], $this->refusals);
            $this->assertStringNotContainsString($key->plainTextToken, json_encode($this->refusals));
            $this->refusals = [];
        }
    }

    /**
     * @param  list<string>  $abilities
     */
    private function withKey(Admin|Customer $account, array $abilities): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($account->createToken('probe', $abilities)->plainTextToken);
    }

    private function assertRefused(TestResponse $response, string $reason): void
    {
        $response->assertForbidden()->assertExactJson(self::REFUSAL);
        $this->assertSame([$reason], array_column($this->refusals, 'reason'));
        $this->refusals = [];
    }
}
