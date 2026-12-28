<?php

namespace Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CreateApiKeyCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_customer_key_opens_the_client_api(): void
    {
        $customer = $this->createCustomerModel();

        $this->withToken($this->createdKey($customer->email, ['--type' => 'client']))->getJson('/api/client/profile')->assertOk();
        $this->assertSame([['client-api']], $customer->tokens()->pluck('abilities')->all());
    }

    public function test_the_chosen_permissions_replace_the_default_ones(): void
    {
        $customer = $this->createCustomerModel();

        $this->createdKey($customer->email, ['--type' => 'client', '--permissions' => ['reselling:*']]);

        $this->assertSame([['reselling:*']], $customer->tokens()->pluck('abilities')->all());
    }

    private function createdKey(string $email, array $options): string
    {
        $this->assertSame(0, Artisan::call('clientxcms:create-api-key', ['name' => 'Bot', 'email' => $email] + $options));
        preg_match('/Token: (\S+)/', Artisan::output(), $found);

        return $found[1];
    }
}
