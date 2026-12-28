<?php

namespace Tests\Feature\Client;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Store\GatewayTypeInterface;
use App\Models\Account\Customer;
use App\Models\Billing\Gateway;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentMethodAddRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET = 5;

    private int $providerCalls = 0;

    private function cardGateway(): Gateway
    {
        $type = \Mockery::mock(GatewayTypeInterface::class);
        $type->shouldReceive('sourceForm')->andReturn('<form></form>');
        $type->shouldReceive('getSources')->andReturn([]);
        $type->shouldReceive('addSource')->andReturnUsing(function () {
            $this->providerCalls++;

            return new PaymentMethodSourceDTO('card_'.$this->providerCalls, 'visa', '4242', '12', '2030', 0, 'savedcard');
        });
        $this->app->instance('tests.savedcard-gateway', $type);
        app(PaymentTypeService::class)->add('savedcard', 'tests.savedcard-gateway');
        GatewayService::forgotAvailable();

        return Gateway::create(['name' => 'Saved card', 'uuid' => 'savedcard', 'status' => 'active']);
    }

    private function addFromWeb(Customer $customer, Gateway $gateway, int $i)
    {
        return $this->actingAs($customer, 'web')->post(route('front.payment-methods.add', ['gateway' => $gateway]), ['stripe_token' => 'tok_'.$i]);
    }

    public function test_a_customer_can_add_a_payment_method(): void
    {
        $gateway = $this->cardGateway();

        $this->addFromWeb(Customer::factory()->create(), $gateway, 1)->assertRedirect()->assertSessionHas('success');

        $this->assertSame(1, $this->providerCalls);
    }

    public function test_payment_method_additions_are_limited_per_customer(): void
    {
        $gateway = $this->cardGateway();
        $customer = Customer::factory()->create();

        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->addFromWeb($customer, $gateway, $i)->assertSessionHas('success');
        }

        $this->addFromWeb($customer, $gateway, self::BUDGET)->assertStatus(429);
        $this->assertSame(self::BUDGET, $this->providerCalls);

        $this->addFromWeb(Customer::factory()->create(), $gateway, 99)->assertSessionHas('success');
    }

    public function test_client_api_shares_the_payment_method_budget(): void
    {
        $gateway = $this->cardGateway();
        $customer = Customer::factory()->create();
        for ($i = 0; $i < self::BUDGET; $i++) {
            $this->addFromWeb($customer, $gateway, $i)->assertSessionHas('success');
        }

        $token = $customer->createToken('client-api', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->postJson('/api/client/payment-methods/'.$gateway->id, ['stripe_token' => 'tok_api'])
            ->assertStatus(429);
        $this->assertSame(self::BUDGET, $this->providerCalls);
    }
}
