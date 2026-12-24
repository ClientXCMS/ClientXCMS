<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\isAdminMiddleware;
use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminRateLimitScopeTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET = 3;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'admin', 'throttle:'.self::BUDGET.',1'])->group(function () {
            Route::get('/admin-limit/alias', fn () => 'ok');
            Route::get('/admin-limit/signed-out', fn () => 'ok')->withoutMiddleware('admin');
        });
        Route::middleware(['web', isAdminMiddleware::class, 'throttle:'.self::BUDGET.',1'])->get('/admin-limit/class', fn () => 'ok');
    }

    /** actingAs() would change the default guard, which the admin middleware does not. */
    private function signIn(?Admin $admin, ?Customer $customer = null): void
    {
        Auth::guard('admin')->forgetUser();
        Auth::guard('web')->forgetUser();
        $admin && Auth::guard('admin')->setUser($admin);
        $customer && Auth::guard('web')->setUser($customer);
        $this->assertSame('web', Auth::getDefaultDriver());
    }

    private function spend(string $uri): void
    {
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->get($uri)->assertOk();
        }
    }

    #[DataProvider('adminRoutes')]
    public function test_each_staff_member_has_their_own_budget(string $uri): void
    {
        [$first, $second] = Admin::factory()->count(2)->create();
        $this->signIn($first);
        $this->spend($uri);
        $this->get($uri)->assertTooManyRequests();

        $this->signIn($second);
        $this->get($uri)->assertOk();
    }

    #[DataProvider('adminRoutes')]
    public function test_a_staff_member_keeps_one_budget_whatever_the_customer_they_are_signed_in_as(string $uri): void
    {
        $admin = Admin::factory()->create();
        [$first, $second] = Customer::factory()->count(2)->create();
        $this->signIn($admin, $first);
        $this->spend($uri);

        $this->signIn($admin, $second);
        $this->get($uri)->assertTooManyRequests();
        $this->signIn($admin);
        $this->get($uri)->assertTooManyRequests();
    }

    public static function adminRoutes(): array
    {
        return ['middleware alias' => ['/admin-limit/alias'], 'middleware class' => ['/admin-limit/class']];
    }

    public function test_an_admin_page_open_to_signed_out_visitors_counts_by_address(): void
    {
        [$first, $second] = Customer::factory()->count(2)->create();
        $this->signIn(null, $first);
        $this->spend('/admin-limit/signed-out');

        $this->signIn(null, $second);
        $this->get('/admin-limit/signed-out')->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/admin-limit/signed-out')->assertOk();
    }
}
