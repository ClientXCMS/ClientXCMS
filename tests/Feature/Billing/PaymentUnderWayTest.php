<?php

namespace Tests\Feature\Billing;

use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

/** An invoice stays as it is while a provider can still confirm its payment, and no longer. */
class PaymentUnderWayTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'invoice', 'minimum_days_to_force_renewal_with_upgrade' => 3]);
    }

    /** A payment page lives 24 hours at most. */
    #[TestWith([23, true])]
    #[TestWith([25, false])]
    public function test_a_payment_page_is_waited_for_as_long_as_it_lives(int $hours, bool $expected): void
    {
        $invoice = $this->onPaymentPage();

        $this->travel($hours)->hours();

        $this->assertSame($expected, $invoice->isBeingPaid());
    }

    public function test_a_customer_who_left_the_payment_page_is_no_longer_paying(): void
    {
        $invoice = $this->onPaymentPage();

        InvoiceLog::log($invoice, InvoiceLog::PAYMENT_LEFT, ['gateway' => 'stripe']);
        $this->assertFalse($invoice->isBeingPaid());

        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->assertTrue($invoice->isBeingPaid());
        $this->assertNotSame('admin.invoices.show.logs.statuses.payment_left', __('admin.invoices.show.logs.statuses.payment_left'));
    }

    /** Leaving the page of a gateway says nothing of the page of another one. */
    public function test_the_page_of_each_gateway_is_waited_for_on_its_own(): void
    {
        $invoice = $this->onPaymentPage();
        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'paypal']);

        InvoiceLog::log($invoice, InvoiceLog::PAYMENT_LEFT, ['gateway' => 'stripe']);
        $this->assertTrue($invoice->isBeingPaid());

        InvoiceLog::log($invoice, InvoiceLog::PAYMENT_LEFT, ['gateway' => 'paypal']);
        $this->assertFalse($invoice->isBeingPaid());
    }

    public function test_a_debit_refused_by_a_gateway_leaves_the_page_of_another_one_under_way(): void
    {
        array_map($this->createGateway(...), ['stripe', 'paypal']);
        $invoice = $this->onPaymentPage();
        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'paypal']);
        $invoice->update(['paymethod' => 'paypal']);

        $this->postStripeEvent(['metadata' => ['invoice_id' => $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')]], 'checkout.session.async_payment_failed')->assertOk();

        $this->assertSame([true, 'paypal'], [$invoice->fresh()->isBeingPaid(), $invoice->fresh()->paymethod]);
        $this->assertSame('stripe', $invoice->logs()->where('status', InvoiceLog::FAILED_INVOICE)->sole()->context['gateway']);
    }

    public function test_a_page_that_expires_leaves_the_debit_accepted_by_another_gateway_under_way(): void
    {
        array_map($this->createGateway(...), ['stripe', 'mollie']);
        $invoice = $this->createInvoice(['external_id' => 'tr_proof']);
        $this->postStripeEvent(['payment_status' => 'unpaid', 'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_intent' => 'pi_test_proof', 'metadata' => ['invoice_id' => $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')]])->assertOk();

        $this->mollieTells($invoice, 'expired');

        $this->assertTrue($invoice->fresh()->isBeingPaid());
    }

    /** The customer goes to pay a renewal, gives up, then asks for an upgrade: one invoice to pay. */
    public function test_an_upgrade_takes_the_place_of_a_renewal_whose_payment_was_given_up(): void
    {
        [$small, $big] = array_map(fn (int $price) => $this->createProductModel('active', 10, ['monthly' => $price]), [10, 15]);
        PricingService::forgot();
        $customer = $this->createCustomerModel();
        $service = $this->createServiceModel($customer->id, prices: []);
        $service->update(['billing' => 'monthly', 'product_id' => $small->id, 'expires_at' => now()->addDays(6)]);
        $renewal = ServiceService::createRenewalInvoice($service->fresh(), 'monthly');
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        InvoiceLog::log($renewal, InvoiceLog::PAYMENT_LEFT, ['gateway' => 'stripe']);

        $upgrade = InvoiceService::createInvoiceFromUpgrade($service->fresh(), $big);

        $this->assertSame([Invoice::STATUS_CANCELLED, Invoice::STATUS_PENDING], [$renewal->fresh()->status, $upgrade->fresh()->status]);
        $this->assertEqualsCanonicalizing(['renewal', 'upgrade'], $upgrade->items()->pluck('type')->all());
    }

    /** A direct debit is confirmed or refused within a few working days. */
    #[TestWith([13, true])]
    #[TestWith([15, false])]
    public function test_a_saved_account_is_waited_for_fourteen_days(int $days, bool $expected): void
    {
        $invoice = $this->createInvoice();
        SavedPaymentService::recordTaken($invoice, 'mollie', 'tr_proof');

        $this->travel($days)->days();

        $this->assertSame($expected, $invoice->isBeingPaid());
    }

    public function test_a_debit_accepted_on_the_payment_page_outlives_it(): void
    {
        $this->createGateway('stripe');
        $invoice = $this->onPaymentPage();
        $session = ['payment_status' => 'unpaid', 'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_intent' => 'pi_test_proof', 'metadata' => ['invoice_id' => $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')]];

        $this->postStripeEvent($session)->assertOk();
        $this->travel(3)->days();
        $this->assertSame([true, Invoice::STATUS_PENDING], [$invoice->fresh()->isBeingPaid(), $invoice->fresh()->status]);

        $this->postStripeEvent($session, 'checkout.session.async_payment_failed')->assertOk();
        $this->assertSame([false, Invoice::STATUS_FAILED], [$invoice->fresh()->isBeingPaid(), $invoice->fresh()->status]);
    }

    #[TestWith(['failed', InvoiceLog::FAILED_INVOICE])]
    #[TestWith(['expired', InvoiceLog::PAYMENT_LEFT])]
    #[TestWith(['canceled', InvoiceLog::PAYMENT_LEFT])]
    public function test_a_payment_the_provider_ends_is_no_longer_waited_for(string $status, string $log): void
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(['external_id' => 'tr_proof']);
        $this->mollieTells($invoice, 'pending');
        $this->travel(3)->days();
        $this->assertTrue($invoice->fresh()->isBeingPaid());

        $this->mollieTells($invoice, $status);
        $this->mollieTells($invoice, $status);

        $this->assertSame([false, Invoice::STATUS_PENDING], [$invoice->fresh()->isBeingPaid(), $invoice->fresh()->status]);
        $this->assertSame(1, $invoice->logs()->where('status', $log)->count());
    }

    public function test_the_end_of_a_former_payment_leaves_the_last_one_under_way(): void
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(['external_id' => 'tr_last']);
        SavedPaymentService::recordTaken($invoice, 'mollie', 'tr_last');

        $this->mollieTells($invoice, 'expired');

        $this->assertSame([true, 'tr_last'], [$invoice->fresh()->isBeingPaid(), $invoice->fresh()->external_id]);
    }

    /** Staff read and mark this failure: it names no payment. */
    public function test_a_failure_ends_every_payment_of_its_gateway_only(): void
    {
        $invoice = $this->createInvoice();
        SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');
        SavedPaymentService::recordTaken($invoice, 'mollie', 'tr_1');

        InvoiceLog::log($invoice, InvoiceLog::FAILED_INVOICE, ['gateway' => 'stripe', 'external_id' => null]);

        $this->assertSame([false, true], [SavedPaymentService::isAwaited($invoice, 'pi_1'), SavedPaymentService::isAwaited($invoice, 'tr_1')]);
    }

    /** Refused once, the invoice fails; the next debit can be refused too. */
    public function test_a_debit_refused_on_a_failed_invoice_is_no_longer_waited_for(): void
    {
        $this->createGateway('stripe');
        $invoice = $this->onPaymentPage();
        $session = fn (string $payment) => ['payment_status' => 'unpaid', 'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_intent' => $payment, 'metadata' => ['invoice_id' => $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')]];
        $this->postStripeEvent($session('pi_1'), 'checkout.session.async_payment_failed')->assertOk();
        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->postStripeEvent($session('pi_2'))->assertOk();
        $this->assertTrue($invoice->fresh()->isBeingPaid());

        foreach (range(1, 2) as $ignored) {
            $this->postStripeEvent($session('pi_2'), 'checkout.session.async_payment_failed')->assertOk();
        }

        $this->assertSame([false, Invoice::STATUS_FAILED], [$invoice->fresh()->isBeingPaid(), $invoice->fresh()->status]);
        $this->assertSame([null, 'pi_2'], $invoice->logs()->where('status', InvoiceLog::FAILED_INVOICE)->orderBy('id')->get()->pluck('context.external_id')->all());
    }

    private function onPaymentPage(): Invoice
    {
        $invoice = $this->createInvoice();
        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);

        return $invoice;
    }

    private function mollieTells(Invoice $invoice, string $status): void
    {
        $this->fakeMolliePayment($invoice, '100.00', $status);
        $this->post('/gateways/mollie/notification', ['id' => 'tr_proof'])->assertOk();
    }
}
