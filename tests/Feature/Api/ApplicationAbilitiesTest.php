<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Admin\Security\ApiKeysController;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApplicationAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string[]> the abilities each application route accepts, by route name */
    private function acceptedAbilities(): array
    {
        return collect(Route::getRoutes()->getRoutesByName())
            ->filter(fn ($route, string $name) => str_starts_with($name, 'api.application.'))
            ->map(fn ($route) => collect($route->gatherMiddleware())
                ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'ability:'))
                ->flatMap(fn (string $middleware) => explode(',', substr($middleware, 8)))
                ->diff(['*'])->values()->all())
            ->all();
    }

    public function test_the_key_screen_offers_the_ability_of_each_route(): void
    {
        $routes = $this->acceptedAbilities();
        $offered = [...ApiKeysController::allowedAbilities(), 'health', 'license'];

        $this->assertNotEmpty($routes);
        $this->assertSame([], array_keys(array_filter($routes, fn (array $abilities) => array_intersect($abilities, $offered) === [])));
    }

    public function test_the_groups_and_labels_of_the_key_screen_are_translated(): void
    {
        foreach (ApiKeysController::getAbilities() as $group => $abilities) {
            foreach ([$group, ...array_values($abilities)] as $label) {
                $this->assertDoesNotMatchRegularExpression('/^[a-z_]+(\.[a-z_]+)+$/', $label);
            }
        }
    }

    #[DataProvider('earlierAbilities')]
    public function test_a_key_created_with_an_earlier_ability_name_is_accepted(string $ability, string $route): void
    {
        $this->assertContains($ability, $this->acceptedAbilities()['api.application.'.$route]);
    }

    public static function earlierAbilities(): array
    {
        return [
            'pricing:index' => ['pricing:index', 'pricings.index'],
            'pricing:store' => ['pricing:store', 'pricings.store'],
            'pricing:show' => ['pricing:show', 'pricings.show'],
            'pricing:update' => ['pricing:update', 'pricings.update'],
            'pricing:delete' => ['pricing:delete', 'pricings.delete'],
            'services:terminate' => ['services:terminate', 'services.expire'],
            'actionlogs:index' => ['actionlogs:index', 'logs.index'],
            'actionlogs:show' => ['actionlogs:show', 'logs.show'],
        ];
    }

    #[DataProvider('keys')]
    public function test_a_key_reaches_the_routes_of_its_abilities_only(string $ability, string $url): void
    {
        $token = Admin::factory()->create()->createToken('integration', [$ability])->plainTextToken;

        $this->withToken($token)->getJson('/api/application/'.$url)->assertOk();
        $this->withToken($token)->getJson('/api/application/customers')->assertForbidden();
    }

    public static function keys(): array
    {
        return [
            ['pricing:index', 'pricings'],
            ['pricings:index', 'pricings'],
            ['actionlogs:index', 'logs'],
            ['logs:index', 'logs'],
            ['cancellation_reasons:index', 'cancellation_reasons'],
            ['cancellation_reasons:analytics', 'cancellation_reasons_analytics'],
        ];
    }

    public function test_a_terminate_key_ends_a_service(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id);
        $token = Admin::factory()->create()->createToken('integration', ['services:terminate'])->plainTextToken;

        $this->withToken($token)->postJson("/api/application/services/{$service->id}/expire")->assertOk();

        $this->assertSame('expired', DB::table('services')->where('id', $service->id)->value('status'));
    }
}
