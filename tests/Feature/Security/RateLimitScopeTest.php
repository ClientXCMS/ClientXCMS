<?php

namespace Tests\Feature\Security;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RateLimitScopeTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET = 3;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('throttle:'.self::BUDGET.',1')->group(function () {
            Route::get('/rate-limit-scope/first', fn () => 'ok');
            Route::get('/rate-limit-scope/second', fn () => 'ok');
            Route::post('/rate-limit-scope/first', fn () => 'ok');
            Route::get('/rate-limit-scope/items/{item}', fn () => 'ok');
        });
    }

    public function test_a_limit_still_stops_requests_past_its_budget(): void
    {
        $this->spend('/rate-limit-scope/first', self::BUDGET);

        $this->get('/rate-limit-scope/first')->assertStatus(429);
    }

    public function test_a_route_keeps_one_budget_whatever_its_parameters(): void
    {
        $this->spend('/rate-limit-scope/items/1', self::BUDGET);

        $this->get('/rate-limit-scope/items/2')->assertStatus(429);
    }

    public function test_a_guest_spending_one_route_keeps_the_budget_of_another(): void
    {
        $this->spend('/rate-limit-scope/first', self::BUDGET);

        $this->get('/rate-limit-scope/second')->assertOk();
        $this->post('/rate-limit-scope/first')->assertOk();
    }

    public function test_a_customer_spending_one_route_keeps_the_budget_of_another(): void
    {
        $this->actingAs(Customer::factory()->create(), 'web');
        $this->spend('/rate-limit-scope/first', self::BUDGET);

        $this->get('/rate-limit-scope/second')->assertOk();
    }

    public function test_a_customer_and_a_staff_member_with_the_same_id_keep_separate_budgets(): void
    {
        [$customer, $admin] = $this->createCustomerAndAdminWithTheSameId();
        $this->actingAs($customer, 'web');
        $this->spend('/rate-limit-scope/first', self::BUDGET);

        $this->actingAs($admin, 'admin');
        $this->get('/rate-limit-scope/first')->assertOk();
    }

    private function spend(string $uri, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->get($uri)->assertOk();
        }
    }
}
