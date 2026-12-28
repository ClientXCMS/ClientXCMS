<?php

namespace Tests\Feature\Architecture;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiDocumentationTest extends TestCase
{
    use RefreshDatabase;

    private const VERBS = ['get', 'post', 'put', 'patch', 'delete'];

    public function test_every_route_of_the_api_is_documented_with_its_verb_and_its_address(): void
    {
        $documented = array_keys($this->operations());
        $undocumented = [];
        $known = [];
        foreach ($this->routes() as $route) {
            $names = $this->operationNames($route);
            $known = array_merge($known, $names);
            if (array_intersect($names, $documented) === []) {
                $undocumented[] = implode(' or ', $names);
            }
        }

        $this->assertGreaterThan(100, count($known));
        $this->assertSame([], $undocumented, 'Routes without documentation.');
        $this->assertSame([], array_values(array_diff($documented, $known)), 'Documentation without a route.');
    }

    public function test_every_operation_of_the_application_api_names_the_ability_of_its_key(): void
    {
        $operations = $this->operations();
        $checked = 0;
        foreach ($this->routes() as $route) {
            $ability = Str::of(collect($route->gatherMiddleware())->first(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'ability:')))->after(':')->before(',');
            foreach ($ability->isEmpty() ? [] : array_intersect($this->operationNames($route), array_keys($operations)) as $name) {
                $this->assertStringContainsString("Ability: `{$ability}`", $operations[$name]['description'] ?? '', $name);
                $checked++;
            }
        }

        $this->assertGreaterThan(80, $checked);
    }

    public function test_every_security_scheme_in_use_is_defined(): void
    {
        $document = $this->generated();
        $used = collect($this->operations())->pluck('security')->push($document['security'])->flatten(1)->filter()->flatMap(fn (array $scheme) => array_keys($scheme))->unique();

        $this->assertSame([], $used->diff(array_keys($document['components']['securitySchemes']))->all());
    }

    public function test_the_published_document_is_the_generated_one(): void
    {
        $published = json_decode(File::get(base_path('bootstrap/api-docs/api-docs.json')), true);

        // The address of the instance is the only value that depends on where the document is generated.
        $this->assertSame(
            json_encode(array_diff_key($this->generated(), ['servers' => 0]), JSON_PRETTY_PRINT),
            json_encode(array_diff_key($published, ['servers' => 0]), JSON_PRETTY_PRINT),
            'Run php artisan l5-swagger:generate and commit bootstrap/api-docs/api-docs.json.'
        );
    }

    /** @return array<string, array{string}> */
    public static function updates(): array
    {
        return collect(['invoices', 'departments', 'tickets', 'coupons', 'servers', 'subdomains'])->mapWithKeys(fn ($resource) => [$resource => [$resource]])->all();
    }

    #[DataProvider('updates')]
    public function test_an_update_documented_with_put_is_served_by_put_and_by_post(string $resource): void
    {
        foreach (['PUT', 'POST'] as $verb) {
            $route = Router::getRoutes()->match(Request::create("/api/application/{$resource}/1", $verb));

            $this->assertSame("api.application.{$resource}.update", $route->getName());
            $this->assertContains("ability:{$resource}:update,*", $route->gatherMiddleware());
        }
    }

    private function generated(): array
    {
        static $document = null;
        if ($document === null) {
            $folder = storage_path('framework/testing/api-docs');
            config(['l5-swagger.defaults.paths.docs' => $folder]);
            $this->artisan('l5-swagger:generate')->assertSuccessful()->run();
            $document = json_decode(File::get($folder.'/api-docs.json'), true);
            File::deleteDirectory($folder);
        }

        return $document;
    }

    /** @return array<string, array> */
    private function operations(): array
    {
        $operations = [];
        foreach ($this->generated()['paths'] as $path => $item) {
            foreach (array_intersect_key($item, array_flip(self::VERBS)) as $verb => $operation) {
                $operations[$this->operationName($verb, $path)] = $operation;
            }
        }

        return $operations;
    }

    /** @return list<Route> */
    private function routes(): array
    {
        return array_values(array_filter(
            Router::getRoutes()->getRoutes(),
            fn (Route $route) => Str::startsWith($route->uri(), ['api/application/', 'api/client/']) && str_starts_with(ltrim($route->getActionName(), '\\'), 'App\\Http\\Controllers\\')
        ));
    }

    /** @return list<string> */
    private function operationNames(Route $route): array
    {
        return array_map(fn (string $verb) => $this->operationName($verb, Str::after($route->uri(), 'api')), array_values(array_diff($route->methods(), ['HEAD'])));
    }

    // The name of a parameter is not part of the address.
    private function operationName(string $verb, string $path): string
    {
        return strtoupper($verb).' '.preg_replace('/\{[^}]+\}/', '{}', $path);
    }
}
