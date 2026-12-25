<?php

namespace Tests\Feature\Api;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class KeyBeforeSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Declared the way an extension does it: its own group.
        foreach (['api/client/probe', 'api/application/probe'] as $path) {
            Route::middleware(['api', 'auth:sanctum'])->get($path, fn () => response()->json(['account' => auth()->id(), 'web' => auth('web')->id(), 'admin' => auth('admin')->id()]));
        }
    }

    public function test_a_browser_session_alone_still_opens_an_extension_route(): void
    {
        $customer = Customer::factory()->create();

        $this->fromBrowserOf($customer)->getJson('/api/client/probe')->assertOk()->assertExactJson(['account' => $customer->id, 'web' => $customer->id, 'admin' => null]);
    }

    public function test_a_customer_key_names_the_account_whatever_the_session(): void
    {
        [$inBrowser, $ofKey] = Customer::factory()->count(2)->create();
        $key = $ofKey->createToken('probe', ['client-api'])->plainTextToken;

        foreach (['withCookie', 'withUnencryptedCookie'] as $cookie) {
            $this->fromBrowserOf($inBrowser, cookie: $cookie)->withToken($key)->getJson('/api/client/probe')->assertOk()->assertExactJson(['account' => $ofKey->id, 'web' => null, 'admin' => null]);
        }
        $this->fromBrowserOf($inBrowser)->withToken($key)->getJson('/api/client/profile')->assertOk()->assertJsonFragment(['email' => $ofKey->email]);
    }

    public function test_a_staff_key_names_the_account_whatever_the_session(): void
    {
        [$inBrowser, $ofKey] = Admin::factory()->count(2)->create();

        $this->fromBrowserOf($inBrowser, 'admin')->withToken($ofKey->createToken('probe', ['*'])->plainTextToken)->getJson('/api/application/probe')
            ->assertOk()->assertExactJson(['account' => $ofKey->id, 'web' => null, 'admin' => null]);
    }

    #[TestWith(['unknown'])]
    #[TestWith(['0|unknown'])]
    #[TestWith(['name|unknown'])]
    public function test_a_refused_key_does_not_fall_back_to_the_session(string $key): void
    {
        $this->fromBrowserOf(Customer::factory()->create())->withToken($key)->getJson('/api/client/probe')->assertUnauthorized();
    }

    public function test_an_ended_key_does_not_fall_back_to_the_session(): void
    {
        $customer = Customer::factory()->create();
        $key = $customer->createToken('probe', ['client-api'], now()->subMinute())->plainTextToken;

        $this->fromBrowserOf($customer)->withToken($key)->getJson('/api/client/probe')->assertUnauthorized();
    }

    public function test_a_call_with_a_key_leaves_the_browser_session_open(): void
    {
        $customer = Customer::factory()->create();
        $key = $customer->createToken('probe', ['client-api'])->plainTextToken;

        $response = $this->fromBrowserOf($customer)->withToken($key)->getJson('/api/client/probe')->assertOk();

        $this->assertSame([], $response->headers->getCookies());
    }

    // Only the cookie leads to this session: actingAs() would set the account whatever the request holds.
    private function fromBrowserOf(Admin|Customer $account, string $guard = 'web', string $cookie = 'withCookie'): static
    {
        $session = $this->app['session']->driver();
        $session->flush();
        $session->setId($id = Str::random(40));
        $session->put($this->app['auth']->guard($guard)->getName(), $account->id);
        $session->save();
        $session->flush();
        $this->app['auth']->forgetGuards();

        $this->defaultCookies = $this->unencryptedCookies = [];

        return $this->flushHeaders()->withCredentials()->{$cookie}(config('session.cookie'), $id)->withHeader('Referer', 'http://localhost/');
    }
}
