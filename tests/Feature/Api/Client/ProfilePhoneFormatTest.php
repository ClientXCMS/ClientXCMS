<?php

namespace Tests\Feature\Api\Client;

use App\Models\Account\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProfilePhoneFormatTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::factory()->create(['phone' => '0176010380']);
        $this->token = $this->customer->createToken('client-api', ['*'])->plainTextToken;
    }

    public function test_the_api_profile_accepts_the_phone_numbers_the_site_accepts(): void
    {
        foreach (['0612345678', '+33612345678', '+33 6 12 34 56 78 ext. 12'] as $phone) {
            $this->updatePhone($phone)->assertOk();
            $this->assertSame($phone, $this->customer->fresh()->getRawOriginal('phone'));
        }
    }

    public function test_the_api_profile_refuses_a_value_that_is_not_a_phone_number(): void
    {
        foreach (['not-a-phone', '12', 612345678, ['0612345678'], '+33   6   12   34   56   78 ext. 12'] as $phone) {
            $this->updatePhone($phone)->assertStatus(422)->assertJsonValidationErrors('phone');
        }

        $this->assertSame('0176010380', $this->customer->fresh()->getRawOriginal('phone'));
    }

    public function test_the_api_profile_still_clears_the_phone_number(): void
    {
        $this->updatePhone(null)->assertOk();

        $this->assertEmpty($this->customer->fresh()->getRawOriginal('phone'));
    }

    public function test_the_api_profile_keeps_the_phone_number_when_it_is_not_sent(): void
    {
        $this->withToken($this->token)->putJson('/api/client/profile', ['firstname' => 'Updated'])->assertOk();

        $this->assertSame('0176010380', $this->customer->fresh()->getRawOriginal('phone'));
    }

    private function updatePhone(mixed $phone): TestResponse
    {
        return $this->withToken($this->token)->putJson('/api/client/profile', ['phone' => $phone]);
    }
}
