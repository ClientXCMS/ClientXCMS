<?php

namespace Tests\Feature\Architecture;

use App\Extensions\BaseAddonServiceProvider;
use App\Extensions\BaseModuleServiceProvider;
use App\Http\Middleware\isAdminMiddleware;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route as Router;
use Tests\Fixtures\PermissionDeclaringController;
use Tests\Support\Architecture\ProbesAdminRoutes;
use Tests\Support\Architecture\RegistersOptionalRoutes;
use Tests\TestCase;

class ExtensionAdminRoutePermissionTest extends TestCase
{
    use ProbesAdminRoutes, RefreshDatabase, RegistersOptionalRoutes;

    private const VERBS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** @var array<int, array<string, mixed>> */
    private array $reported = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            if ($event->message === 'extensions.admin_route.permission_not_declared') {
                $this->reported[] = ['level' => $event->level] + $event->context;
            }
        });
    }

    public function test_an_extension_route_that_declares_a_permission_refuses_a_role_without_it(): void
    {
        $this->registerExtensionRoutes();
        $staff = $this->staffWithoutPermission();

        $this->assertNull($this->defectOf($staff, 'GET architecture/extension/declared'));
        $this->assertNull($this->defectOf($staff, 'POST architecture/extension/declared'));
        $this->assertSame([], $this->reported);
    }

    public function test_an_extension_route_that_declares_a_permission_lets_in_a_role_that_holds_it(): void
    {
        $this->registerExtensionRoutes();

        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/extension/declared'))->assertNoContent();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF_PROFILE]), 'admin')->get(admin_prefix('architecture/extension/declared'))->assertForbidden();
    }

    public function test_a_route_that_declares_two_permissions_asks_for_both(): void
    {
        $this->registerExtensionRoutes();

        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/extension/two'))->assertForbidden();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF_PROFILE]), 'admin')->get(admin_prefix('architecture/extension/two'))->assertForbidden();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF, Permission::MANAGE_STAFF_PROFILE]), 'admin')->get(admin_prefix('architecture/extension/two'))->assertNoContent();
    }

    public function test_a_controller_declares_the_permission_of_its_routes(): void
    {
        $this->registerExtensionRoutes();
        $staff = $this->staffWithoutPermission();

        $this->assertNull($this->defectOf($staff, 'GET architecture/extension/controller'));
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/extension/controller'))->assertNoContent();
        $this->assertSame([], $this->reported);
    }

    public function test_a_route_may_ask_for_one_permission_among_several(): void
    {
        $this->registerExtensionRoutes();

        $this->be($this->createAdminWithPermissions([Permission::MANAGE_ROLES]), 'admin')->get(admin_prefix('architecture/extension/either'))->assertForbidden();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF_PROFILE]), 'admin')->get(admin_prefix('architecture/extension/either'))->assertNoContent();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/extension/either'))->assertNoContent();
    }

    public function test_a_declaration_that_names_no_permission_refuses(): void
    {
        $this->registerExtensionRoutes();

        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/extension/unnamed'))->assertForbidden();
    }

    public function test_a_page_open_to_any_staff_member_declares_it(): void
    {
        $this->registerExtensionRoutes();

        $this->be($this->createAdminWithPermissions([]), 'admin')->get(admin_prefix('architecture/extension/open'))->assertNoContent();
        $this->assertSame([], $this->reported);
    }

    public function test_an_extension_route_without_a_declaration_is_refused_before_its_action_and_reported_once_a_day(): void
    {
        $this->registerExtensionRoutes();
        $staff = $this->createAdminWithPermissions([]);

        $this->be($staff, 'admin')->get(admin_prefix('architecture/extension/undeclared'))->assertForbidden();
        $this->be($staff, 'admin')->get(admin_prefix('architecture/extension/undeclared'))->assertForbidden();
        $this->be($staff, 'admin')->post(admin_prefix('architecture/extension/undeclared'))->assertForbidden();

        $this->assertFalse(Cache::has('architecture.extension.undeclared'));
        $this->assertSame([
            ['level' => 'warning', 'method' => 'GET', 'route' => admin_prefix('architecture/extension/undeclared'), 'action' => 'Closure'],
            ['level' => 'warning', 'method' => 'POST', 'route' => admin_prefix('architecture/extension/undeclared'), 'action' => 'Closure'],
        ], $this->reported);

        $this->travel(25)->hours();
        $this->be($staff, 'admin')->get(admin_prefix('architecture/extension/undeclared'))->assertForbidden();
        $this->assertCount(3, $this->reported);
    }

    public function test_an_extension_route_that_only_checks_its_permission_itself_is_refused_and_reported(): void
    {
        $this->registerExtensionRoutes();

        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->delete(admin_prefix('architecture/extension/checked'))->assertForbidden();
        $this->assertSame([admin_prefix('architecture/extension/checked')], array_column($this->reported, 'route'));
    }

    public function test_a_route_that_left_the_staff_sign_in_out_is_not_refused(): void
    {
        Router::middleware(['web', 'admin'])->get(admin_prefix('architecture/extension/public'), fn () => response()->noContent())->withoutMiddleware(isAdminMiddleware::class);

        $this->get(admin_prefix('architecture/extension/public'))->assertNoContent();
        $this->assertSame([], $this->reported);
    }

    public function test_every_admin_route_registered_outside_the_core_refuses_a_role_without_permission(): void
    {
        $this->registerExtensionRoutes();
        $this->app->register(new class($this->app) extends BaseAddonServiceProvider
        {
            public function boot(): void
            {
                Router::middleware(['web', 'admin'])->match(['PUT', 'PATCH'], admin_prefix('architecture/provider/silent'), fn () => response()->noContent());
            }
        });
        $staff = $this->staffWithoutPermission();
        $open = ['GET /api/documentation', 'GET /docs/api-docs.json', 'GET architecture/extension/open'];
        $routes = array_diff_key($this->extensionAdminRoutes(self::VERBS), array_flip($open));
        $this->assertCount(11, $routes);

        $faulty = [];
        foreach ($routes as $key => $route) {
            $defect = $this->refusalDefect($staff, $key, $route);
            $faulty[] = $defect === $key.' answered 403 without checking a permission' ? null : $defect;
        }

        $this->assertSame([], array_values(array_filter($faulty)));
    }

    public function test_an_administrator_role_is_not_reported(): void
    {
        $this->registerExtensionRoutes();
        $staff = $this->createAdminWithPermissions([]);
        $staff->role->update(['is_admin' => true]);

        $this->be($staff->fresh(), 'admin')->get(admin_prefix('architecture/extension/undeclared'))->assertNoContent();
        $this->assertSame([], $this->reported);
    }

    public function test_a_core_route_is_not_reported(): void
    {
        $staff = $this->createAdminWithPermissions([]);

        $this->be($staff, 'admin')->get(admin_prefix('profile'))->assertOk();
        $this->be($staff, 'admin')->get('/docs/api-docs.json')->assertOk();
        $this->assertSame([], $this->reported);
    }

    public function test_every_admin_route_registered_outside_the_core_group_declares_a_permission(): void
    {
        $this->assertGreaterThan(100, count($this->adminRoutes(self::VERBS)));
        $this->assertSame(['GET /api/documentation', 'GET /docs/api-docs.json'], array_keys($this->extensionAdminRoutes(self::VERBS)));

        $this->assertSame([], array_keys(array_filter($this->extensionAdminRoutes(self::VERBS), fn (Route $route) => ! $this->declaresPermission($route))), 'These routes are registered outside routes/admin.php: declare their permission with the "permission" middleware.');
    }

    public function test_the_routes_an_extension_registers_are_told_apart_from_the_core(): void
    {
        $this->registerExtensionRoutes();

        $this->assertSame([
            'GET /api/documentation',
            'GET /docs/api-docs.json',
            'GET architecture/extension/declared',
            'GET architecture/extension/two',
            'GET architecture/extension/either',
            'GET architecture/extension/unnamed',
            'GET architecture/extension/open',
            'GET architecture/extension/controller',
            'GET architecture/extension/undeclared',
            'POST architecture/extension/declared',
            'POST architecture/extension/undeclared',
            'DELETE architecture/extension/checked',
        ], array_keys($this->extensionAdminRoutes(self::VERBS)));
    }

    public function test_an_extension_declares_one_permission_for_all_its_admin_routes(): void
    {
        $this->registerExtensionRoutes();
        $this->app->register(new class($this->app) extends BaseAddonServiceProvider
        {
            public function boot(): void
            {
                Router::middleware(['web', 'admin'])->prefix(admin_prefix('architecture/provider'))->group(function () {
                    Router::get('/page', fn () => response()->noContent());
                    Router::post('/page', fn () => response()->noContent());
                    Router::get('/own', fn () => response()->noContent())->middleware('permission:'.Permission::MANAGE_STAFF_PROFILE);
                });
                Router::middleware('web')->get('/architecture/provider/public', fn () => response()->noContent());
            }

            protected function adminPermission(): string
            {
                return Permission::MANAGE_STAFF;
            }
        });
        $staff = $this->staffWithoutPermission();

        $this->assertNull($this->defectOf($staff, 'GET architecture/provider/page'));
        $this->assertNull($this->defectOf($staff, 'POST architecture/provider/page'));
        $this->assertNull($this->defectOf($staff, 'GET architecture/provider/own'));
        $this->assertSame([], $this->reported);
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/provider/page'))->assertNoContent();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF_PROFILE]), 'admin')->get(admin_prefix('architecture/provider/own'))->assertNoContent();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF_PROFILE]), 'admin')->get(admin_prefix('architecture/provider/page'))->assertForbidden();
        $this->assertFalse($this->declaresPermission($this->extensionAdminRoutes(self::VERBS)['GET architecture/extension/undeclared']));
        $this->be($this->createAdminWithPermissions([]), 'admin')->get(admin_prefix('profile'))->assertOk();
        auth('admin')->logout();
        $this->get('/architecture/provider/public')->assertNoContent();
    }

    public function test_an_extension_that_declares_several_permissions_asks_for_one_of_them(): void
    {
        $this->app->register(new class($this->app) extends BaseModuleServiceProvider
        {
            public function boot(): void
            {
                Router::middleware(['web', 'admin'])->get(admin_prefix('architecture/provider/several'), fn () => response()->noContent());
            }

            protected function adminPermission(): array
            {
                return [Permission::MANAGE_STAFF, Permission::MANAGE_STAFF_PROFILE];
            }
        });

        $staff = $this->staffWithoutPermission();
        $this->assertNull($this->refusalDefect($staff, 'GET architecture/provider/several', $this->extensionAdminRoutes(self::VERBS)['GET architecture/provider/several']));
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_ROLES]), 'admin')->get(admin_prefix('architecture/provider/several'))->assertForbidden();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/provider/several'))->assertNoContent();
        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF_PROFILE]), 'admin')->get(admin_prefix('architecture/provider/several'))->assertNoContent();
    }

    public function test_the_routes_of_an_extension_that_declares_nothing_are_refused(): void
    {
        $this->app->register(new class($this->app) extends BaseAddonServiceProvider
        {
            public function boot(): void
            {
                Router::middleware(['web', 'admin'])->get(admin_prefix('architecture/provider/silent'), fn () => response()->noContent());
            }
        });

        $this->be($this->createAdminWithPermissions([Permission::MANAGE_STAFF]), 'admin')->get(admin_prefix('architecture/provider/silent'))->assertForbidden();
        $this->assertSame([admin_prefix('architecture/provider/silent')], array_column($this->reported, 'route'));
    }

    private function registerExtensionRoutes(): void
    {
        Router::middleware(['web', 'admin', 'permission:'.Permission::MANAGE_STAFF])->prefix(admin_prefix('architecture/extension'))->group(function () {
            Router::get('/declared', fn () => response()->noContent());
            Router::post('/declared', fn () => response()->noContent());
        });
        Router::middleware(['web', 'admin'])->prefix(admin_prefix('architecture/extension'))->group(function () {
            Router::get('/two', fn () => response()->noContent())->middleware('permission:'.Permission::MANAGE_STAFF.','.Permission::MANAGE_STAFF_PROFILE);
            Router::get('/either', fn () => response()->noContent())->middleware('permission:'.Permission::MANAGE_STAFF.'|'.Permission::MANAGE_STAFF_PROFILE);
            Router::get('/unnamed', fn () => response()->noContent())->middleware('permission');
            Router::get('/open', fn () => response()->noContent())->middleware('permission:'.Permission::ALLOWED);
            Router::get('/controller', [PermissionDeclaringController::class, 'index']);
            Router::get('/undeclared', fn () => response()->noContent());
            Router::post('/undeclared', fn () => tap(response()->noContent(), fn () => Cache::put('architecture.extension.undeclared', true)));
            Router::delete('/checked', fn () => staff_aborts_permission(Permission::MANAGE_STAFF));
        });
    }

    private function defectOf(Admin $staff, string $key): ?string
    {
        $routes = $this->extensionAdminRoutes(self::VERBS);
        $this->assertArrayHasKey($key, $routes);

        return $this->refusalDefect($staff, $key, $routes[$key]);
    }
}
