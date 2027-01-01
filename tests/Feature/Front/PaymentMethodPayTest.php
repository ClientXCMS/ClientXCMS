<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Billing\Invoice;
use App\Models\Billing\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Billing\FakesSavedCardGateway;
use Tests\TestCase;

/** An invoice is paid with the saved methods of the customer who is signed in, the ones that its page offers. */
class PaymentMethodPayTest extends TestCase
{
    use FakesSavedCardGateway;
    use RefreshDatabase;

    private Customer $owner;

    private Customer $subUser;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->fakeSavedCardGateway();
        $this->owner = Customer::factory()->create();
        $this->owner->setDefaultPaymentMethod('card_'.$this->owner->id);
        $this->subUser = Customer::factory()->create();
        CustomerAccountAccess::create([
            'owner_customer_id' => $this->owner->id,
            'sub_customer_id' => $this->subUser->id,
            'permissions' => ['invoice.show', 'invoice.pay'],
            'all_services' => true,
        ]);
        $this->invoice = Invoice::factory()->create([
            'customer_id' => $this->owner->id,
            'status' => Invoice::STATUS_PENDING,
            'paymethod' => 'paypal_method',
            'currency' => 'EUR',
            'subtotal' => 40,
            'tax' => 0,
            'total' => 40,
        ]);
    }

    private function payAs(Customer $customer, mixed $method)
    {
        return $this->actingAs($customer)->post(route('front.payment-methods.pay', $this->invoice), ['paymentmethod' => $method]);
    }

    private function assertPaidWithTheCardOf(Customer $customer): void
    {
        $this->assertSame([$customer->id], $this->charged);
        $this->assertSame([Invoice::STATUS_PAID, 'savedcard', 'card_'.$customer->id], array_values($this->invoice->fresh()->only('status', 'paymethod', 'payment_method_id')));
        $page = $this->actingAs($this->owner)->get(route('front.invoices.show', $this->invoice));
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        $page->assertOk()->assertSee('Saved card');
    }

    #[TestWith(['default'])]
    #[TestWith(['card_'])]
    public function test_the_owner_pays_with_their_own_card(string $method): void
    {
        $this->payAs($this->owner, $method === 'card_' ? 'card_'.$this->owner->id : $method)->assertSessionHas('success');

        $this->assertPaidWithTheCardOf($this->owner);
    }

    #[TestWith(['default'])]
    #[TestWith(['card_'])]
    public function test_a_sub_user_pays_the_invoice_of_the_owner_with_their_own_card(string $method): void
    {
        $this->payAs($this->subUser, $method === 'card_' ? 'card_'.$this->subUser->id : $method)->assertSessionHas('success');

        $this->assertPaidWithTheCardOf($this->subUser);
    }

    public function test_a_sub_user_pays_with_the_methods_of_their_account_only(): void
    {
        $this->payAs($this->subUser, 'card_'.$this->owner->id)->assertSessionHas('error', __('store.checkout.payment_method_not_found'));

        $this->assertSame([], $this->charged);
        $this->assertSame([Invoice::STATUS_PENDING, 'paypal_method', null], array_values($this->invoice->fresh()->only('status', 'paymethod', 'payment_method_id')));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([['default']])]
    public function test_a_request_that_names_no_method_is_told_so(mixed $method): void
    {
        $this->payAs($this->owner, $method)->assertSessionHas('error', __('store.checkout.payment_method_not_found'));

        $this->assertSame([[], Invoice::STATUS_PENDING], [$this->charged, $this->invoice->fresh()->status]);
    }

    /** The next renewals are still paid by the owner. */
    public function test_the_card_of_a_sub_user_stays_out_of_the_account_and_the_renewals_of_the_owner(): void
    {
        $service = $this->createServiceModel($this->owner->id);
        $service->update(['invoice_id' => $this->invoice->id]);
        $subscription = Subscription::createOrUpdateForService($service, Subscription::DEFAULT_PAYMENT_METHOD);

        $this->payAs($this->subUser, 'card_'.$this->subUser->id)->assertSessionHas('success');

        $this->assertSame('card_'.$this->owner->id, Customer::find($this->owner->id)->getDefaultPaymentMethod());
        $this->assertNull(Customer::find($this->subUser->id)->getDefaultPaymentMethod());
        $this->assertSame(Subscription::DEFAULT_PAYMENT_METHOD, $subscription->fresh()->payment_method_id);

        $next = Invoice::factory()->create(['customer_id' => $this->owner->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'EUR', 'subtotal' => 40, 'tax' => 0, 'total' => 40]);
        $service->fresh()->update(['invoice_id' => $next->id]);
        $this->assertTrue($subscription->fresh()->tryRenew()->success);
        $this->assertSame([$this->subUser->id, $this->owner->id], $this->charged);
    }
}
