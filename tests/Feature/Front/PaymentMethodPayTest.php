<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Account\CustomerAccountAccess;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Billing\FakesSavedCardGateway;
use Tests\TestCase;

class PaymentMethodPayTest extends TestCase
{
    use FakesSavedCardGateway;
    use RefreshDatabase;

    private function setUpAccounts(): array
    {
        $this->fakeSavedCardGateway();
        $owner = Customer::factory()->create();
        $owner->setDefaultPaymentMethod('card_'.$owner->id);
        $sub = Customer::factory()->create();
        CustomerAccountAccess::create([
            'owner_customer_id' => $owner->id,
            'sub_customer_id' => $sub->id,
            'permissions' => ['invoice.show', 'invoice.pay'],
            'all_services' => true,
        ]);
        $invoice = Invoice::factory()->create([
            'customer_id' => $owner->id,
            'status' => Invoice::STATUS_PENDING,
            'currency' => 'EUR',
            'subtotal' => 40,
            'tax' => 0,
            'total' => 40,
        ]);

        return [$owner, $sub, $invoice];
    }

    public function test_owner_pays_with_its_own_default_card(): void
    {
        [$owner, , $invoice] = $this->setUpAccounts();

        $this->actingAs($owner)->post(route('front.payment-methods.pay', ['invoice' => $invoice]), ['paymentmethod' => 'default'])
            ->assertSessionHas('success');

        $this->assertSame([$owner->id], $this->charged);
        $this->assertSame('savedcard', $invoice->fresh()->paymethod);
    }

    public function test_sub_user_cannot_pay_with_the_owner_saved_cards(): void
    {
        [$owner, $sub, $invoice] = $this->setUpAccounts();

        foreach (['default', 'card_'.$owner->id] as $paymentMethod) {
            $this->actingAs($sub)->post(route('front.payment-methods.pay', ['invoice' => $invoice]), ['paymentmethod' => $paymentMethod])
                ->assertSessionHas('error');
        }

        $this->assertSame([], $this->charged);
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_sub_user_pays_the_owner_invoice_with_its_own_saved_card(): void
    {
        [, $sub, $invoice] = $this->setUpAccounts();

        $this->actingAs($sub)->post(route('front.payment-methods.pay', ['invoice' => $invoice]), ['paymentmethod' => 'card_'.$sub->id])
            ->assertSessionHas('success');

        $this->assertSame([$sub->id], $this->charged);
    }
}
