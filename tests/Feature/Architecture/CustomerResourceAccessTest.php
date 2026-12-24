<?php

namespace Tests\Feature\Architecture;

use App\Http\Middleware\ThrottleRequests;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Provisioning\Service;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every customer route that names a resource asks its policy, and answers 404 when the policy refuses.
 */
class CustomerResourceAccessTest extends TestCase
{
    use RefreshDatabase;

    private const CONTROLLERS = ['App\Http\Controllers\Front\\', 'App\Http\Controllers\Api\Client\\'];

    /** @return array<string, array{string, int}> the route parameter, and the least number of routes that use it */
    public static function resources(): array
    {
        return [
            'invoice' => ['invoice', 13],
            'service' => ['service', 16],
            'ticket' => ['ticket', 12],
        ];
    }

    #[DataProvider('resources')]
    public function test_the_resource_of_another_customer_answers_404_on_every_route(string $parameter, int $atLeast): void
    {
        $resource = $this->resourceOf($this->createCustomerModel()->id, $parameter);
        $visitor = $this->createCustomerModel();
        $token = $visitor->createToken('test', ['*'])->plainTextToken;
        $refusals = 0;
        Gate::after(function ($user, string $ability, $result, array $arguments) use (&$refusals, $resource) {
            $refused = $result instanceof Response ? $result->denied() : ! $result;
            $refusals += (int) ($refused && $arguments[0] instanceof Model && $arguments[0]->is($resource));
        });
        $routes = $this->routesNaming($parameter);
        $this->assertGreaterThanOrEqual($atLeast, $routes->count());

        $defects = $routes->map(function (Route $route) use ($parameter, $resource, $visitor, $token, &$refusals) {
            $refusals = 0;
            $status = $this->visit($route, $this->address($route, $parameter, $resource), $visitor, $token)->status();

            return $status === 404 && $refusals > 0 ? null : $route->methods()[0].' '.$route->uri().": status {$status}, {$refusals} refusal(s)";
        })->filter()->values()->all();

        $this->assertSame([], $defects);
    }

    #[DataProvider('resources')]
    public function test_a_missing_resource_answers_the_same_as_the_one_of_another_customer(string $parameter): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $resource = $this->resourceOf($this->createCustomerModel()->id, $parameter);
        $visitor = $this->createCustomerModel();
        $token = $visitor->createToken('test', ['*'])->plainTextToken;

        foreach ($this->routesNaming($parameter) as $route) {
            $foreign = $this->visit($route, $this->address($route, $parameter, $resource), $visitor, $token);
            $missing = $this->visit($route, $this->address($route, $parameter, 999999), $visitor, $token);

            $this->assertSame([404, $foreign->getContent()], [$missing->status(), $missing->getContent()], $route->uri());
            if (str_starts_with($route->uri(), 'api/')) {
                $this->assertNotEmpty($foreign->json('error'));
            }
        }
    }

    public function test_the_controllers_leave_the_owner_to_the_policies(): void
    {
        $lines = [];
        foreach (Finder::create()->files()->name('*.php')->in([app_path('Http/Controllers/Front'), app_path('Http/Controllers/Api/Client')]) as $file) {
            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('/->(?:owner_|sub_)?customer_id\s*[!=]==?/', $line)) {
                    $lines[] = $file->getRelativePathname().':'.($number + 1);
                }
            }
        }

        $this->assertSame([], $lines);
    }

    private function routesNaming(string $parameter): Collection
    {
        return collect(Router::getRoutes()->getRoutes())->filter(
            fn (Route $route) => in_array($parameter, $route->parameterNames(), true)
                && collect(self::CONTROLLERS)->contains(fn (string $namespace) => str_starts_with($route->getActionName(), $namespace))
        );
    }

    private function visit(Route $route, string $address, Customer $visitor, string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();
        str_starts_with($route->uri(), 'api/') ? $this->withToken($token) : $this->flushHeaders()->actingAs($visitor, 'web');

        return $this->json($route->methods()[0], $address);
    }

    private function address(Route $route, string $parameter, Model|int $resource): string
    {
        $key = $resource instanceof Model ? $resource->getAttribute($route->bindingFieldFor($parameter) ?? $resource->getRouteKeyName()) : $resource;
        $values = [
            $parameter => $key,
            'product' => $this->createProductModel()->id,
            'gateway' => 'balance',
            'message' => SupportMessage::first()?->id,
        ];

        return '/'.preg_replace_callback('/\{(\w+)(?::\w+)?\??\}/', fn (array $match) => (string) ($values[$match[1]] ?? '1'), $route->uri());
    }

    private function resourceOf(int $customerId, string $parameter): Model
    {
        return match ($parameter) {
            'invoice' => Invoice::factory()->create(['customer_id' => $customerId, 'status' => Invoice::STATUS_PENDING]),
            'service' => Service::find($this->createServiceModel($customerId)->id),
            'ticket' => tap(SupportTicket::factory()->create(['customer_id' => $customerId]), fn (SupportTicket $ticket) => $ticket->addMessage('Hello', $customerId)),
        };
    }
}
