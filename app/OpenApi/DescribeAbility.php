<?php

namespace App\OpenApi;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use OpenApi\Analysis;
use OpenApi\Annotations\Operation;
use OpenApi\Generator;

/** Adds to each documented operation the ability that its route asks of the key. */
class DescribeAbility
{
    public function __invoke(Analysis $analysis): void
    {
        $abilities = [];
        foreach (Router::getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $verb) {
                $abilities[$this->name($verb, Str::after($route->uri(), 'api'))] = $this->ability($route);
            }
        }

        foreach ($analysis->getAnnotationsOfType(Operation::class) as $operation) {
            $ability = $abilities[$this->name($operation->method, $operation->path)] ?? null;
            if ($ability !== null) {
                $description = Generator::isDefault($operation->description) ? '' : $operation->description."\n\n";
                $operation->description = $description."Ability: `{$ability}`";
            }
        }
    }

    // The first ability is the one offered when a key is created, the others are its earlier names.
    private function ability(Route $route): ?string
    {
        $middleware = collect($route->middleware())->first(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'ability:'));

        return $middleware === null ? null : Str::of($middleware)->after(':')->before(',')->toString();
    }

    private function name(string $verb, string $path): string
    {
        return strtoupper($verb).' '.preg_replace('/\{[^}]+\}/', '{}', $path);
    }
}
