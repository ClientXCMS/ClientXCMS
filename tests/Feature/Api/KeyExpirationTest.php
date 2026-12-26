<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\RequireAdminPassword;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\TestCase;

class KeyExpirationTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-10 12:00:00'));
        $this->admin = $this->createAdminWithPermissions([Permission::MANAGE_API_KEYS, Permission::SHOW_CUSTOMERS]);
    }

    public function test_a_key_created_without_an_end_stays_accepted(): void
    {
        $key = $this->createdKey([]);

        $this->travel(400)->days();

        $this->assertAccepted($key);
    }

    public function test_a_key_is_accepted_until_the_end_that_was_chosen(): void
    {
        $key = $this->createdKey(['expires_at' => now()->addDays(60)->toDateTimeString()]);

        $this->travel(60)->days();
        $this->travel(-1)->minutes();
        $this->assertAccepted($key);

        $this->travel(2)->minutes();
        $this->assertRefused($key);
    }

    public function test_the_key_of_a_customer_connection_keeps_the_limit_of_the_configuration(): void
    {
        config(['sanctum.expiration' => 60 * 24 * 30]);
        $customer = $this->createCustomerModel();
        $key = $customer->createToken('client-api', ['client-api'])->plainTextToken;

        $this->travel(29)->days();
        $this->assertAccepted($key, '/api/client/profile');

        $this->travel(2)->days();
        $this->assertRefused($key, '/api/client/profile');
    }

    public function test_a_customer_key_is_accepted_until_the_end_written_on_it(): void
    {
        config(['sanctum.expiration' => 60 * 24 * 30]);
        $customer = $this->createCustomerModel();
        $long = $customer->createToken('Reseller', ['client-api'], now()->addDays(90))->plainTextToken;
        $short = $customer->createToken('Phone', ['client-api'], now()->addDays(5))->plainTextToken;

        $this->travel(6)->days();
        $this->assertRefused($short, '/api/client/profile');

        $this->travel(83)->days();
        $this->assertAccepted($long, '/api/client/profile');

        $this->travel(2)->days();
        $this->assertRefused($long, '/api/client/profile');
    }

    public function test_the_key_of_a_pending_second_factor_lasts_five_minutes(): void
    {
        $customer = $this->createCustomerModel();
        $customer->forceFill(['password' => Hash::make('password123')])->save();
        $customer->twoFactorEnable((new Google2FA)->generateSecretKey());

        $key = $this->postJson('/api/client/auth/login', ['email' => $customer->email, 'password' => 'password123'])
            ->assertOk()->assertJson(['requires_2fa' => true])->json('token');
        $this->assertSame(now()->addMinutes(5)->toDateTimeString(), $customer->tokens()->sole()->expires_at->toDateTimeString());

        $this->travel(6)->minutes();
        $this->callWith($key, '/api/client/auth/2fa/verify', 'post')->assertUnauthorized();
    }

    public function test_a_shorter_limit_applies_to_the_connections_already_open(): void
    {
        config(['sanctum.expiration' => 60 * 24 * 30]);
        $key = $this->createCustomerModel()->createToken('client-api', ['client-api'])->plainTextToken;
        $this->travel(2)->days();
        $this->assertAccepted($key, '/api/client/profile');

        config(['sanctum.expiration' => 60 * 24]);
        $this->assertRefused($key, '/api/client/profile');
    }

    public function test_the_page_shows_the_end_of_each_key(): void
    {
        $this->admin->createToken('Without end');
        $this->admin->createToken('Later', ['*'], Carbon::parse('2027-03-04 05:06:00'));
        $this->admin->createToken('Ended', ['*'], Carbon::parse('2027-01-02 03:04:00'));

        $this->asAdmin()->get(route('admin.api-keys.index'))->assertOk()
            ->assertSeeInOrder([__('global.expiration'), 'Without end', __('global.never'), 'Later', '04/03/27 05:06', 'Ended', __('admin.api_keys.expired', ['date' => '02/01/27 03:04'])]);
    }

    public function test_the_page_shows_the_last_use_of_each_key(): void
    {
        $this->admin->createToken('Used')->accessToken->forceFill(['last_used_at' => '2027-01-08 09:10:00'])->save();
        $this->admin->createToken('Unused', ['*'], Carbon::parse('2027-03-04 05:06:00'));

        $this->asAdmin()->get(route('admin.api-keys.index'))->assertOk()
            ->assertSeeInOrder([__('admin.api_keys.last_used'), 'Used', '08/01/27 09:10', 'Unused', __('global.never'), '04/03/27 05:06']);
    }

    public function test_a_renewed_key_keeps_its_end_or_the_duration_of_an_ended_one(): void
    {
        $live = $this->admin->createToken('Live', ['customers:index'], now()->addDays(10))->accessToken;
        $ended = $this->admin->createToken('Ended', ['customers:index'], now()->addDays(5))->accessToken;
        $end = $live->expires_at;
        $this->travel(7)->days();

        foreach ([[$live, $end], [$ended, now()->addDays(5)]] as [$token, $expected]) {
            $this->asAdmin()->put(route('admin.api-keys.rotate', $token->id))->assertRedirect(route('admin.api-keys.index'));
            $this->assertNull(PersonalAccessToken::find($token->id));
            $this->assertSame($expected->toDateTimeString(), PersonalAccessToken::where('name', $token->name)->sole()->expires_at->toDateTimeString());
        }
    }

    public function test_the_update_leaves_the_keys_in_service_untouched_and_dates_the_end_of_the_refused_ones(): void
    {
        config(['sanctum.expiration' => 60 * 24 * 30]);
        $ids = [];
        foreach ([
            'in service' => [29, null, null],
            'in service with an end' => [29, 90, null],
            'refused' => [31, null, null],
            'refused before its end' => [40, 90, null],
            'ended' => [40, 5, null],
            'used past the limit in force' => [45, null, 1],
        ] as $name => [$age, $end, $usedDaysAgo]) {
            $token = $this->admin->createToken($name)->accessToken;
            $created = now()->subDays($age);
            $token->forceFill(['created_at' => $created, 'expires_at' => $end ? $created->copy()->addDays($end) : null, 'last_used_at' => $usedDaysAgo ? now()->subDays($usedDaysAgo) : null])->save();
            $ids[$name] = $token->id;
        }
        $end = fn (string $name) => PersonalAccessToken::find($ids[$name])->expires_at?->toDateTimeString();
        $expected = [
            'in service' => null,
            'in service with an end' => $end('in service with an end'),
            'refused' => now()->subDay()->toDateTimeString(),
            'refused before its end' => now()->subDays(10)->toDateTimeString(),
            'ended' => $end('ended'),
            'used past the limit in force' => now()->subDays(15)->toDateTimeString(),
        ];

        $migration = require database_path('migrations/2026_12_24_000002_date_the_end_of_refused_api_keys.php');
        $migration->up();
        $migration->up();

        $this->assertSame($expected, collect($ids)->map(fn ($id, $name) => $end($name))->all());
    }

    public function test_a_key_refused_since_the_limit_was_shortened_stays_refused_after_the_update(): void
    {
        config(['sanctum.expiration' => 60 * 24 * 10]);
        $customer = $this->createCustomerModel();
        $keys = [];
        foreach ([[$this->admin, null], [$this->admin, 90], [$customer, 90]] as [$owner, $end]) {
            $key = $owner->createToken('Bot', ['*']);
            $created = now()->subDays(25);
            // Used at 15 days, when the limit was still 30.
            $key->accessToken->forceFill(['created_at' => $created, 'expires_at' => $end ? $created->copy()->addDays($end) : null, 'last_used_at' => now()->subDays(10)])->save();
            $keys[] = [$key->plainTextToken, $owner === $customer ? '/api/client/profile' : '/api/application/customers'];
        }

        (require database_path('migrations/2026_12_24_000002_date_the_end_of_refused_api_keys.php'))->up();

        foreach ($keys as [$key, $url]) {
            $this->assertRefused($key, $url);
        }
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin, 'admin')->withSession([RequireAdminPassword::SESSION_KEY => now()->timestamp]);
    }

    private function createdKey(array $data): string
    {
        $this->asAdmin()->post(route('admin.api-keys.store'), $data + ['name' => 'Bot', 'permissions' => ['customers:index' => 'true']])
            ->assertRedirect(route('admin.api-keys.index'));
        preg_match('#<code>([^<]+)</code>#', session('success'), $found);

        return $found[1];
    }

    private function assertAccepted(string $key, string $url = '/api/application/customers'): void
    {
        $this->callWith($key, $url)->assertOk();
    }

    private function assertRefused(string $key, string $url = '/api/application/customers'): void
    {
        $this->callWith($key, $url)->assertUnauthorized();
    }

    private function callWith(string $key, string $url, string $method = 'get')
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->withToken($key)->json($method, $url);
    }
}
