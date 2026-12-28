<?php

namespace Tests\Feature\Console;

use App\Models\Account\Customer;
use App\Models\Metadata;
use App\Models\Store\Basket\Basket;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurgeCommandsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_purge_basket_deletes_each_old_anonymous_basket_once(): void
    {
        Carbon::setTestNow('2026-08-25 12:00:00');
        $old = $this->basket(now()->subWeeks(2)->subSecond());
        $atBoundary = $this->basket(now()->subWeeks(2));
        $recent = $this->basket(now()->subWeek());
        $completed = $this->basket(now()->subMonth(), ['completed_at' => now()->subDay()]);
        $identified = $this->basket(now()->subMonth(), ['user_id' => Customer::factory()->create()->id]);

        $this->artisan('clientxcms:purge-basket', ['batchSize' => 10])
            ->expectsOutputToContain('Found 1 basket records to purge.')
            ->expectsOutputToContain('Purged 1 basket records.')
            ->assertExitCode(Command::SUCCESS);

        $this->assertModelMissing($old);
        $this->assertModelExists($atBoundary);
        $this->assertModelExists($recent);
        $this->assertModelExists($completed);
        $this->assertModelExists($identified);
    }

    public function test_purge_api_keys_removes_the_ended_keys_and_leaves_the_team_a_month_to_renew(): void
    {
        Carbon::setTestNow('2026-08-25 12:00:00');
        config(['sanctum.expiration' => 60 * 24 * 30]);
        $customer = Customer::factory()->create();
        $admin = $this->createAdminModel();
        $key = fn ($owner, ?Carbon $end, ?Carbon $created = null) => tap($owner->createToken('Key', ['*'], $end)->accessToken, fn ($token) => $token->forceFill(['created_at' => $created ?? now()])->save());
        $removed = [$key($customer, now()->subSecond()), $key($customer, now()->subYear()), $key($customer, null, now()->subDays(30)), $key($admin, now()->subDays(30))];
        $kept = [$key($customer, now()->addMinute()), $key($customer, null, now()->subDays(29)), $key($customer, now()->addDay(), now()->subYears(2)), $key($admin, now()->subDays(29)), $key($admin, null, now()->subYears(2))];

        $this->artisan('clientxcms:purge-api-keys')->expectsOutputToContain('Deleted 4 API keys.')->assertExitCode(Command::SUCCESS);

        array_map(fn ($token) => $this->assertModelMissing($token), $removed);
        array_map(fn ($token) => $this->assertModelExists($token), $kept);
    }

    public function test_purge_api_keys_keeps_the_customer_keys_without_an_end_when_no_limit_is_set(): void
    {
        config(['sanctum.expiration' => null]);
        $token = Customer::factory()->create()->createToken('Key')->accessToken;
        $token->forceFill(['created_at' => now()->subYears(2)])->save();

        $this->artisan('clientxcms:purge-api-keys')->assertExitCode(Command::SUCCESS);

        $this->assertModelExists($token);
    }

    public function test_purge_metadata_removes_orphans_and_keeps_valid_relations(): void
    {
        $customer = Customer::factory()->create();
        $valid = Metadata::create([
            'model_type' => Customer::class,
            'model_id' => $customer->id,
            'key' => 'valid',
            'value' => '1',
        ]);
        $missingRecord = Metadata::create([
            'model_type' => Customer::class,
            'model_id' => PHP_INT_MAX,
            'key' => 'missing',
            'value' => '1',
        ]);
        $missingClass = Metadata::create([
            'model_type' => 'App\\Models\\MissingModel',
            'model_id' => 1,
            'key' => 'missing-class',
            'value' => '1',
        ]);

        $this->artisan('clientxcms:purge-metadata', ['batchSize' => 1])
            ->assertExitCode(Command::SUCCESS);

        $this->assertModelExists($valid);
        $this->assertModelMissing($missingRecord);
        $this->assertModelMissing($missingClass);
    }

    private function basket(Carbon $createdAt, array $attributes = []): Basket
    {
        $basket = Basket::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'ip_address' => '127.0.0.1',
        ], $attributes));
        $basket->timestamps = false;
        $basket->created_at = $createdAt;
        $basket->updated_at = $createdAt;
        $basket->save();

        return $basket;
    }
}
