<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Subscription;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\SeveralCardsGatewayType;
use Tests\TestCase;

class RemovedPaymentMethodTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        app(PaymentTypeService::class)->add(SeveralCardsGatewayType::UUID, SeveralCardsGatewayType::class);
        $this->createGateway(SeveralCardsGatewayType::UUID);
        GatewayService::forgotAvailable();
        SeveralCardsGatewayType::$cards = ['first', 'old', 'new'];
        SeveralCardsGatewayType::$refusal = null;
        $this->customer = $this->createCustomerModel();
    }

    private function subscription(string $method, string $state = 'active', ?Customer $customer = null): Subscription
    {
        $customer ??= $this->customer;

        return Subscription::create(['customer_id' => $customer->id, 'service_id' => $this->createServiceModel($customer->id)->id, 'state' => $state, 'payment_method_id' => $method]);
    }

    private function remove(string $method): TestResponse
    {
        return $this->actingAs($this->customer->fresh(), 'web')->delete(route('front.payment-methods.delete', ['paymentMethod' => $method]));
    }

    private function nextDebitUses(Subscription $subscription): string
    {
        return $this->customer->fresh()->getSourceById($subscription->fresh()->payment_method_id)->id;
    }

    /** The debit of the day finds a method, and the customer reads which one. */
    #[TestWith(['old'])]
    #[TestWith([Subscription::DEFAULT_PAYMENT_METHOD])]
    public function test_the_renewals_follow_the_next_method_when_the_default_one_is_removed(string $method): void
    {
        $this->customer->setDefaultPaymentMethod('old');
        $subscription = $this->subscription($method);

        $this->remove('old')->assertSessionHas('success', __('client.payment-methods.deleted_next', ['method' => 'first **** **** **** 4242 (12/2030)']));

        $this->assertSame('first', $this->customer->fresh()->getDefaultPaymentMethod());
        $this->assertSame('first', $this->nextDebitUses($subscription));
    }

    public function test_the_renewals_follow_the_default_method_when_another_one_is_removed(): void
    {
        $this->customer->setDefaultPaymentMethod('new');
        $subscription = $this->subscription('old');
        $kept = $this->subscription('first');

        $this->remove('old')->assertSessionHas('success', fn (string $message) => str_contains($message, 'new ****'));

        $this->assertSame('new', $this->customer->fresh()->getDefaultPaymentMethod());
        $this->assertSame(['new', 'first'], [$this->nextDebitUses($subscription), $this->nextDebitUses($kept)]);
    }

    /** A default that is unknown today would leave the renewal without a method. */
    #[TestWith([null])]
    #[TestWith(['removed long ago'])]
    public function test_a_renewal_that_moves_always_finds_a_default_method(?string $default): void
    {
        if ($default !== null) {
            $this->customer->setDefaultPaymentMethod($default);
        }
        $subscription = $this->subscription('old');

        $this->remove('old');

        $this->assertSame('first', $this->nextDebitUses($subscription));
    }

    /** With the last method gone, the next one added becomes the default and takes the renewals over. */
    public function test_the_customer_is_told_when_no_method_is_left(): void
    {
        SeveralCardsGatewayType::$cards = ['old'];
        $this->customer->setDefaultPaymentMethod('old');
        $subscription = $this->subscription('old');

        $this->remove('old')->assertSessionHas('success', __('client.payment-methods.deleted_last'));

        $this->assertNull($this->customer->fresh()->getDefaultPaymentMethod(), 'the next method added becomes the default one');
        $this->assertSame(Subscription::DEFAULT_PAYMENT_METHOD, $subscription->fresh()->payment_method_id);
    }

    /** Some providers add a method on their own page, and do not choose a default one. */
    public function test_the_method_added_once_none_was_left_takes_the_renewals_over(): void
    {
        SeveralCardsGatewayType::$cards = ['old'];
        $this->customer->setDefaultPaymentMethod('old');
        $subscription = $this->subscription('old');
        $this->remove('old');
        $this->assertCount(0, $this->customer->fresh()->paymentMethods(), 'a page shows that none is left');

        SeveralCardsGatewayType::$cards = ['added', 'another'];
        $this->get(route('gateways.source.return', ['gateway' => SeveralCardsGatewayType::UUID]))->assertOk();

        $this->assertNull($this->customer->fresh()->getDefaultPaymentMethod());
        $this->assertSame('added', $this->nextDebitUses($subscription));
        $this->customer->setDefaultPaymentMethod('another');
        $this->assertSame('another', $this->nextDebitUses($subscription), 'the choice of the customer comes first');
    }

    #[TestWith([null, []])]
    #[TestWith(['removed long ago', ['first']])]
    public function test_a_renewal_without_a_method_it_can_use_is_not_debited(?string $default, array $cards): void
    {
        SeveralCardsGatewayType::$cards = $cards;
        if ($default !== null) {
            $this->customer->setDefaultPaymentMethod($default);
        }

        $this->expectExceptionMessage(__('store.checkout.payment_method_not_found'));

        $this->nextDebitUses($this->subscription(Subscription::DEFAULT_PAYMENT_METHOD));
    }

    /** Nothing is said about renewals to a customer who has none, and their default method is not chosen for them. */
    public function test_a_method_without_an_active_renewal_is_removed_as_before(): void
    {
        $stopped = $this->subscription('old', 'cancelled');
        $other = $this->subscription('old', 'active', $this->createCustomerModel());

        $this->remove('old')->assertSessionHas('success', __('client.payment-methods.deleted'));

        $this->assertSame(['first', 'new'], SeveralCardsGatewayType::$cards);
        $this->assertSame([Subscription::DEFAULT_PAYMENT_METHOD, 'old'], [$stopped->fresh()->payment_method_id, $other->fresh()->payment_method_id]);
    }

    public function test_the_default_method_stays_when_an_unused_one_is_removed(): void
    {
        $this->remove('old')->assertSessionHas('success', __('client.payment-methods.deleted'));
        $this->assertNull($this->customer->fresh()->getDefaultPaymentMethod());

        $this->customer->setDefaultPaymentMethod('kept elsewhere');
        $this->remove('new');
        $this->assertSame('kept elsewhere', $this->customer->fresh()->getDefaultPaymentMethod());
    }

    public function test_nothing_moves_when_the_provider_refuses_the_removal(): void
    {
        SeveralCardsGatewayType::$refusal = new \RuntimeException('Refused');
        $this->customer->setDefaultPaymentMethod('old');
        $subscription = $this->subscription('old');

        $this->remove('old');

        $this->assertSame(['old', 'old'], [$this->customer->fresh()->getDefaultPaymentMethod(), $subscription->fresh()->payment_method_id]);
    }

    public function test_the_customer_api_does_the_same(): void
    {
        $this->customer->setDefaultPaymentMethod('old');
        $subscription = $this->subscription('old');
        Sanctum::actingAs($this->customer->fresh(), ['*']);

        $this->deleteJson('/api/client/payment-methods/old')->assertOk()
            ->assertJsonPath('message', __('client.payment-methods.deleted_next', ['method' => 'first **** **** **** 4242 (12/2030)']));

        $this->assertSame('first', $this->nextDebitUses($subscription));
    }
}
