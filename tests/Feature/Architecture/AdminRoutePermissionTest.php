<?php

namespace Tests\Feature\Architecture;

use App\Http\Middleware\isAdminMiddleware;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Illuminate\Validation\Factory;
use Tests\Support\Architecture\RegistersOptionalRoutes;
use Tests\TestCase;

class AdminRoutePermissionTest extends TestCase
{
    use RefreshDatabase, RegistersOptionalRoutes;

    /**
     * Routes any staff member may call: signing in and out, and the member's own profile.
     * This list only gets shorter: a new route checks a permission instead of joining it.
     */
    private const OPEN_TO_ANY_STAFF = [
        'POST login',
        'POST logout',
        'POST forgot-password',
        'POST reset-password',
        'POST confirm-password',
        'POST 2fa',
        'POST 2fa/email',
        'POST 2fa/reset',
        'PUT profile',
        'PUT profile/password',
        'POST profile/security-question',
        'POST profile/2fa',
        'POST profile/2fa/options',
        'POST profile/2fa/trusted/revoke',
        'POST profile/2fa/trusted/revoke-all',
        'POST profile/avatar',
        'DELETE profile/avatar',
        'POST profile/layout/toggle',
        'POST profile/layout/choose',
    ];

    private object $permissions;

    private object $bindings;

    public function test_every_admin_route_that_changes_data_refuses_a_role_without_the_permission(): void
    {
        $staff = $this->staffWithoutPermission();
        $routes = array_diff_key($this->changingAdminRoutes(), array_flip(self::OPEN_TO_ANY_STAFF));
        $this->assertNotEmpty($routes);

        $faulty = [];
        foreach ($routes as $key => $route) {
            $faulty[] = $this->refusalDefect($staff, $key, $route);
        }

        $this->assertSame([], array_values(array_filter($faulty)), 'A role without the permission must get a 403 from each of these routes: check the permission first in the action, with checkPermission() or staff_aborts_permission().');
    }

    public function test_every_route_open_to_any_staff_member_still_exists(): void
    {
        $this->assertSame([], array_values(array_diff(self::OPEN_TO_ANY_STAFF, array_keys($this->changingAdminRoutes()))), 'These entries match no route any more: remove them from the list.');
    }

    public function test_the_routes_of_an_optional_feature_are_checked_too(): void
    {
        $this->assertArrayHasKey('POST domain-tlds', $this->changingAdminRoutes());
    }

    public function test_a_route_that_checks_no_permission_is_reported(): void
    {
        Router::middleware(['web', 'admin'])->prefix(admin_prefix())->group(function () {
            Router::post('/architecture/open', fn () => response()->noContent());
            Router::put('/architecture/refused-for-another-reason', fn () => abort(403));
            Router::delete('/architecture/guarded/{staff}', function (Admin $staff, Request $request) {
                $request->validate(['reason' => 'required']);
                staff_aborts_permission(Permission::MANAGE_STAFF);
            })->middleware('password.confirm.admin');
        });
        $staff = $this->staffWithoutPermission();

        $this->assertSame('POST architecture/open answered 204 instead of 403', $this->defectOf($staff, 'POST architecture/open'));
        $this->assertSame('PUT architecture/refused-for-another-reason answered 403 without checking a permission', $this->defectOf($staff, 'PUT architecture/refused-for-another-reason'));
        $this->assertNull($this->defectOf($staff, 'DELETE architecture/guarded/{staff}'));
    }

    public function test_each_verb_of_a_route_is_called(): void
    {
        Router::middleware(['web', 'admin'])->prefix(admin_prefix())->group(function () {
            Router::match(['PUT', 'PATCH'], '/architecture/two-verbs', fn () => response()->noContent());
            Router::put('/architecture/two-verbs', fn () => staff_aborts_permission(Permission::MANAGE_STAFF));
        });
        $staff = $this->staffWithoutPermission();

        $this->assertNull($this->defectOf($staff, 'PUT architecture/two-verbs'));
        $this->assertSame('PATCH architecture/two-verbs answered 204 instead of 403', $this->defectOf($staff, 'PATCH architecture/two-verbs'));
    }

    public function test_a_route_the_request_does_not_reach_is_reported(): void
    {
        Router::middleware(['web', 'admin'])->prefix(admin_prefix())->group(function () {
            Router::post('/architecture/{slug}', fn () => response()->noContent())->where('slug', '[b-z]+');
            Router::post('/architecture/{id}', fn () => staff_aborts_permission(Permission::MANAGE_STAFF));
        });
        $staff = $this->staffWithoutPermission();

        $this->assertSame(
            'POST architecture/{slug} was not reached by /'.admin_prefix('architecture/1').', which its constraints refuse or another route answers',
            $this->defectOf($staff, 'POST architecture/{slug}')
        );
    }

    public function test_a_route_behind_the_admin_middleware_outside_the_prefix_is_checked(): void
    {
        Router::middleware(['web', 'admin'])->post('/architecture/elsewhere', fn () => response()->noContent());
        $staff = $this->staffWithoutPermission();

        $this->assertSame('POST /architecture/elsewhere answered 204 instead of 403', $this->defectOf($staff, 'POST /architecture/elsewhere'));
    }

    public function test_a_constrained_parameter_gets_a_value_its_route_accepts(): void
    {
        Router::middleware(['web', 'admin'])->prefix(admin_prefix())->group(function () {
            Router::post('/architecture/{word}/{id}/{kind}', fn () => staff_aborts_permission(Permission::MANAGE_STAFF))
                ->whereAlpha('word')->whereUuid('id')->whereIn('kind', ['first', 'second']);
        });

        $this->assertNull($this->defectOf($this->staffWithoutPermission(), 'POST architecture/{word}/{id}/{kind}'));
    }

    private function defectOf(Admin $staff, string $key): ?string
    {
        $routes = $this->changingAdminRoutes();
        $this->assertArrayHasKey($key, $routes);

        return $this->refusalDefect($staff, $key, $routes[$key]);
    }

    /**
     * @return array<string, Route> keyed by verb and path under the administration prefix, or by verb and full path elsewhere
     */
    private function changingAdminRoutes(): array
    {
        $prefix = trim(admin_prefix(), '/');
        $routes = [];
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            foreach (Router::getRoutes()->get($verb) as $route) {
                $underPrefix = $route->uri() === $prefix || str_starts_with($route->uri(), $prefix.'/');
                $inAdmin = $underPrefix || in_array(isAdminMiddleware::class, Router::gatherRouteMiddleware($route), true);
                if ($inAdmin && ltrim((string) $route->getControllerClass(), '\\') !== RedirectController::class) {
                    $routes[$verb.' '.($underPrefix ? ltrim(Str::after($route->uri(), $prefix), '/') : '/'.$route->uri())] = $route;
                }
            }
        }

        return $routes;
    }

    /**
     * Only the permission check may stop the request: the bound models are blank, any body passes validation and the password is confirmed.
     */
    private function staffWithoutPermission(): Admin
    {
        $this->app->instance(SubstituteBindings::class, $this->bindings = new class
        {
            public array $models = [];

            public function handle(Request $request, \Closure $next)
            {
                $route = $request->route();
                foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $parameter) {
                    foreach ([$parameter->getName(), Str::snake($parameter->getName())] as $name) {
                        if ($route->hasParameter($name)) {
                            $route->setParameter($name, $this->models[$name] ?? new ($parameter->getType()->getName()));
                        }
                    }
                }

                return $next($request);
            }
        });
        $this->app->instance('validator', new class($this->app['translator'], $this->app) extends Factory
        {
            public function make(array $data, array $rules, array $messages = [], array $attributes = [])
            {
                return parent::make($data, [], $messages, $attributes);
            }
        });
        Facade::clearResolvedInstance('validator');
        $this->permissions = new class extends Collection
        {
            public array $asked = [];

            public function contains($key, $operator = null, $value = null)
            {
                $this->asked[] = $operator;

                return false;
            }
        };
        $staff = $this->createAdminWithPermissions([]);
        $staff->role->setRelation('permissions', $this->permissions);

        return $staff;
    }

    private function refusalDefect(Admin $staff, string $key, Route $route): ?string
    {
        $this->permissions->asked = [];
        $this->bindings->models = $this->modelsTheRequestNeeds($key);
        $path = preg_replace_callback('/\{(\w+)\??\}/', fn (array $match) => $this->parameterValue($route, $match[1]), $route->uri());
        $response = $this->be($staff, 'admin')
            ->withSession([RequireAdminPassword::SESSION_KEY => now()->unix()])
            ->json(Str::before($key, ' '), '/'.$path);

        return match (true) {
            Router::current() !== $route => $key.' was not reached by /'.$path.', which its constraints refuse or another route answers',
            $response->status() !== 403 => $key.' answered '.$response->status().' instead of 403',
            $this->permissions->asked === [] => $key.' answered 403 without checking a permission',
            default => null,
        };
    }

    /**
     * A request that turns a blank model down before any permission is asked gets a model it accepts.
     *
     * @return array<string, Model>
     */
    private function modelsTheRequestNeeds(string $key): array
    {
        if ($key !== 'POST services/{service}/upgrade') {
            return [];
        }
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $service->update(['product_id' => $this->createProductModel()->id]);
        $this->createProductModel();

        return ['service' => $service->fresh()];
    }

    private function parameterValue(Route $route, string $name): string
    {
        $pattern = '~^(?:'.($route->wheres[$name] ?? '.+').')$~';

        return collect(['1', 'a', (string) Str::uuid(), ...explode('|', $route->wheres[$name] ?? '')])->first(fn (string $value) => preg_match($pattern, $value) === 1, '1');
    }
}
