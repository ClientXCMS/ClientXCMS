<?php

namespace Tests\Feature\Front;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Tests\Support\Billing\FakesSavedCardGateway;
use Tests\TestCase;

class PaymentMethodErrorMessageTest extends TestCase
{
    use FakesSavedCardGateway;
    use RefreshDatabase;

    private const DETAIL = 'SQLSTATE[HY000] provider reply for /srv/app/storage';

    private function invoiceFor(Customer $customer): Invoice
    {
        return Invoice::factory()->create(['customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING, 'currency' => 'EUR', 'subtotal' => 40, 'tax' => 0, 'total' => 40]);
    }

    public function test_failed_card_addition_shows_a_generic_message(): void
    {
        config()->set('app.debug', false);
        $gateway = $this->fakeSavedCardGateway(new \RuntimeException(self::DETAIL));
        $customer = Customer::factory()->create();

        $this->actingAs($customer)->post(route('front.payment-methods.add', ['gateway' => $gateway]))
            ->assertSessionHas('error', __('client.payment-methods.errors.generic'));
    }

    public function test_failed_payment_with_a_saved_card_shows_a_generic_message(): void
    {
        config()->set('app.debug', false);
        $this->fakeSavedCardGateway(new \RuntimeException(self::DETAIL));
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceFor($customer);

        $this->actingAs($customer)->post(route('front.payment-methods.pay', ['invoice' => $invoice]), ['paymentmethod' => 'card_'.$customer->id])
            ->assertSessionHas('error', __('client.payment-methods.errors.generic'));
    }

    public function test_declined_payment_with_a_saved_card_shows_a_generic_message(): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->context['reason'] ?? null;
        });
        $this->fakeSavedCardGateway(self::DETAIL);
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceFor($customer);

        $this->actingAs($customer)->post(route('front.payment-methods.pay', ['invoice' => $invoice]), ['paymentmethod' => 'card_'.$customer->id])
            ->assertSessionHas('error', __('client.alerts.invoice_payment_failed'));
        $this->assertContains(self::DETAIL, $logged, 'the gateway reply must stay in the log');
    }

    public function test_successful_card_addition_and_payment_report_success(): void
    {
        $gateway = $this->fakeSavedCardGateway();
        $customer = Customer::factory()->create();
        $invoice = $this->invoiceFor($customer);

        $this->actingAs($customer)->post(route('front.payment-methods.add', ['gateway' => $gateway]))->assertSessionHas('success');
        $this->actingAs($customer)->post(route('front.payment-methods.pay', ['invoice' => $invoice]), ['paymentmethod' => 'card_'.$customer->id])->assertSessionHas('success');
    }
}
