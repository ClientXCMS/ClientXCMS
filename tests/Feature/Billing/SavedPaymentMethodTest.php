<?php

namespace Tests\Feature\Billing;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Mail\Invoice\SubscriptionFailedEmail;
use App\Models\Billing\Invoice;
use App\Models\Billing\PaymentTransaction;
use App\Models\Billing\Subscription;
use App\Models\Billing\SubscriptionLog;
use App\Services\Core\PaymentTypeService;
use App\Services\Store\GatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return array<string, array> */
    public static function closings(): array
    {
        return [
            'still to pay' => [fn (Invoice $invoice) => null, 1, true],
            'cancelled' => [fn (Invoice $invoice) => $invoice->cancel(), 0, true],
            'cancelled, once paid' => [function (Invoice $invoice) {
                $invoice->cancel();
                $invoice->recordUnappliedPayment('tr_1', 100, 'EUR', ScriptedGatewayType::UUID);
            }, 0, true],
            'deleted' => [fn (Invoice $invoice) => $invoice->delete(), 0, true],
            'paid another way' => [fn (Invoice $invoice) => $invoice->fill(['paymethod' => 'stripe', 'external_id' => 'pi_1'])->complete(), 0, false],
        ];
    }

    /** The money can be taken for an invoice closed meanwhile: staff check that payment. */
    #[DataProvider('closings')]
    public function test_the_customer_reads_that_a_renewal_was_refused_only_for_an_invoice_still_to_pay(\Closure $close, int $emails, bool $retried): void
    {
        ScriptedGatewayType::$answer = 'refused';
        ScriptedGatewayType::$onCharge = fn (Invoice $invoice) => $close(Invoice::find($invoice->id));
        $invoice = $this->invoiceToPay();
        $service = $this->createServiceModel($invoice->customer_id);
        $service->update(['invoice_id' => $invoice->id]);
        Subscription::createOrUpdateForService($service, $this->card($invoice))->update(['billing_day' => now()->day]);

        $this->artisan('services:notify-expiration')->run();

        $this->assertCount(1, ScriptedGatewayType::$charges);
        Notification::assertSentToTimes($invoice->customer, SubscriptionFailedEmail::class, $emails);
        $this->assertSame($retried, $service->fresh()->hasMetadata('renewal_error'));
        $this->assertSame(0, SubscriptionLog::count());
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
