<?php

namespace Tests\Support\Architecture;

use App\Http\Middleware\isAdminMiddleware;
use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Illuminate\Validation\Factory;

/**
 * Calls administration routes as a staff member whose role holds no permission, and tells why a route does not refuse.
 */
trait ProbesAdminRoutes
{
    private object $permissions;

    private object $bindings;

    /**
     * @param  array<int, string>  $verbs
     * @return array<string, Route> keyed by verb and path under the administration prefix, or by verb and full path elsewhere
     */
    protected function adminRoutes(array $verbs): array
    {
        $prefix = trim(admin_prefix(), '/');
        $routes = [];
        foreach ($verbs as $verb) {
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
     * The administration routes an extension registered: the core marks its own.
     *
     * @param  array<int, string>  $verbs
     * @return array<string, Route>
     */
    protected function extensionAdminRoutes(array $verbs): array
    {
        return array_filter($this->adminRoutes($verbs), fn (Route $route) => $route->getAction('core') !== true);
    }

    protected function declaresPermission(Route $route): bool
    {
        return collect(Router::gatherRouteMiddleware($route))->contains(fn ($middleware) => is_string($middleware) && Str::before($middleware, ':') === 'App\\Http\\Middleware\\RequirePermission');
    }

    /**
     * Only the permission check may stop the request: the bound models are blank, any body passes validation and the password is confirmed.
     */
    protected function staffWithoutPermission(): Admin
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

    protected function refusalDefect(Admin $staff, string $key, Route $route): ?string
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
    protected function modelsTheRequestNeeds(string $key): array
    {
        return [];
    }

    private function parameterValue(Route $route, string $name): string
    {
        $pattern = '~^(?:'.($route->wheres[$name] ?? '.+').')$~';

        return collect(['1', 'a', (string) Str::uuid(), ...explode('|', $route->wheres[$name] ?? '')])->first(fn (string $value) => preg_match($pattern, $value) === 1, '1');
    }
}
