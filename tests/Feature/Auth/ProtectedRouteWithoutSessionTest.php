<?php

namespace Tests\Feature\Auth;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProtectedRouteWithoutSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('auth:sanctum')->any('/extension/data', fn () => response()->json(['email' => auth()->user()->email]));
    }

    #[DataProvider('verbs')]
    public function test_a_caller_without_an_account_is_unauthenticated(string $verb): void
    {
        $this->json($verb, '/extension/data')->assertUnauthorized()->assertJsonStructure(['message']);
        $this->json($verb, '/extension/data', [], ['Authorization' => 'Bearer unknown'])->assertUnauthorized();
    }

    public static function verbs(): array
    {
        return [['GET'], ['POST'], ['DELETE']];
    }

    public function test_a_browser_without_an_account_is_led_to_the_sign_in(): void
    {
        $this->get('/extension/data')->assertRedirect(route('login'));
    }

    #[DataProvider('accounts')]
    public function test_a_key_is_answered_whether_its_address_is_confirmed_or_not(bool $confirmed): void
    {
        $customer = Customer::factory()->create(['email_verified_at' => $confirmed ? now() : null]);
        $this->assertSame($confirmed, $customer->fresh()->hasVerifiedEmail());

        $this->withToken($customer->createToken('test')->plainTextToken)->getJson('/extension/data')
            ->assertOk()->assertExactJson(['email' => $customer->email]);
    }

    public static function accounts(): array
    {
        return ['confirmed' => [true], 'not confirmed yet' => [false]];
    }
}
