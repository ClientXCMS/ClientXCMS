<?php

namespace Tests\Feature\Architecture;

use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\Support\Architecture\RegistersOptionalRoutes;
use Tests\TestCase;

class RouteActionExistsTest extends TestCase
{
    use RegistersOptionalRoutes;

    public function test_every_route_leads_to_a_public_method_that_exists(): void
    {
        $this->assertSame([], $this->routesWithoutAction(Router::getRoutes()->getRoutes()), 'These routes are declared but nothing answers them.');
    }

    public function test_a_route_declared_on_a_method_that_is_missing_or_not_public_is_reported(): void
    {
        $missing = Router::get('/architecture/missing-method', [self::class, 'noSuchMethod']);
        $unknown = Router::get('/architecture/unknown-class', 'Tests\\Feature\\Architecture\\NoSuchController@index');
        $private = Router::get('/architecture/private-method', [self::class, 'routesWithoutAction']);
        $present = Router::get('/architecture/present', [RedirectController::class, '__invoke']);

        $this->assertSame([
            'GET architecture/missing-method -> '.self::class.'@noSuchMethod',
            'GET architecture/unknown-class -> Tests\\Feature\\Architecture\\NoSuchController@index',
            'GET architecture/private-method -> '.self::class.'@routesWithoutAction',
        ], $this->routesWithoutAction([$missing, $unknown, $private, $present]));
    }

    /**
     * @param  iterable<Route>  $routes
     * @return list<string>
     */
    private function routesWithoutAction(iterable $routes): array
    {
        $faulty = [];
        foreach ($routes as $route) {
            $uses = $route->getAction('uses');
            if (! is_string($uses)) {
                continue;
            }
            [$class, $method] = array_pad(explode('@', $uses, 2), 2, '__invoke');
            if (! class_exists($class) || ! method_exists($class, $method) || ! (new \ReflectionMethod($class, $method))->isPublic()) {
                $faulty[] = $route->methods()[0].' '.$route->uri().' -> '.$uses;
            }
        }

        return $faulty;
    }
}
