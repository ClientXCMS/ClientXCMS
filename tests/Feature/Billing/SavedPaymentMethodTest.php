<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Billing\Invoice;
use App\Models\Billing\PaymentTransaction;
use App\Models\Billing\Subscription;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\ScriptedGatewayType;
use Tests\TestCase;

/** A saved payment method is charged once for an invoice, and the invoice names it. */
class SavedPaymentMethodTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private array $announced = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        app(PaymentTypeService::class)->add(ScriptedGatewayType::UUID, ScriptedGatewayType::class);
        $this->createGateway(ScriptedGatewayType::UUID);
        GatewayService::forgotAvailable();
        [ScriptedGatewayType::$charges, ScriptedGatewayType::$answer, ScriptedGatewayType::$onCharge] = [[], 'paid', null];
        Event::listen(InvoiceCompleted::class, fn (InvoiceCompleted $event) => $this->announced[] = $event->invoice->only('paymethod', 'payment_method_id'));
    }

    protected function invoiceToPay(): Invoice
    {
        return $this->createInvoice(['paymethod' => 'paypal_method'], $this->createCustomerModel());
    }

    private function card(Invoice $invoice): string
    {
        return 'scripted_'.$invoice->customer_id;
    }

    private function payAs(string $who, Invoice $invoice): void
    {
        match ($who) {
            'customer' => $this->actingAs($invoice->customer)->post(route('front.payment-methods.pay', $invoice), ['paymentmethod' => $this->card($invoice)]),
            'staff' => $this->performAdminAction('POST', route('admin.invoices.pay', $invoice), ['source' => $this->card($invoice)]),
            'subscription' => $this->renew($invoice),
        };
    }

    private function renew(Invoice $invoice): void
    {
        $service = $this->createServiceModel($invoice->customer_id);
        $service->update(['invoice_id' => $invoice->id]);
        rescue(fn () => Subscription::createOrUpdateForService($service, $this->card($invoice))->fresh()->tryRenew(), report: false);
    }

    #[TestWith(['customer'])]
    #[TestWith(['staff'])]
    #[TestWith(['subscription'])]
    public function test_a_paid_invoice_names_the_saved_method_before_anyone_is_told(string $who): void
    {
        $invoice = $this->invoiceToPay();
        $method = ['paymethod' => ScriptedGatewayType::UUID, 'payment_method_id' => $this->card($invoice)];

        $this->payAs($who, $invoice);

        $this->assertSame([$method], $this->announced);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame($method, $invoice->fresh()->only('paymethod', 'payment_method_id'));
        $this->assertSame([ScriptedGatewayType::UUID], PaymentTransaction::where('invoice_id', $invoice->id)->pluck('payment_method')->all());
    }

    #[TestWith(['customer'])]
    #[TestWith(['subscription'])]
    public function test_an_invoice_keeps_its_method_when_the_saved_one_is_refused(string $who): void
    {
        ScriptedGatewayType::$answer = 'refused';
        $invoice = $this->invoiceToPay();

        $this->payAs($who, $invoice);

        $this->assertCount(1, ScriptedGatewayType::$charges);
        $this->assertSame([Invoice::STATUS_PENDING, 'paypal_method', null], array_values($invoice->fresh()->only('status', 'paymethod', 'payment_method_id')));
    }

    public function test_an_invoice_whose_saved_method_is_not_confirmed_yet_names_it(): void
    {
        ScriptedGatewayType::$answer = 'awaited';
        $invoice = $this->invoiceToPay();

        $this->payAs('customer', $invoice);

        $this->assertSame([Invoice::STATUS_PENDING, ScriptedGatewayType::UUID, $this->card($invoice)], array_values($invoice->fresh()->only('status', 'paymethod', 'payment_method_id')));
    }

    public function test_an_invoice_paid_by_another_gateway_during_the_charge_keeps_the_method_that_settled_it(): void
    {
        ScriptedGatewayType::$onCharge = fn (Invoice $invoice) => Invoice::find($invoice->id)->fill(['paymethod' => 'stripe', 'external_id' => 'pi_1'])->complete();
        $invoice = $this->invoiceToPay();

        $this->payAs('customer', $invoice);

        $this->assertSame([Invoice::STATUS_PAID, 'stripe', null], array_values($invoice->fresh()->only('status', 'paymethod', 'payment_method_id')));
    }
}
