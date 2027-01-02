<?php

namespace Tests\Feature\Billing;

use App\Exceptions\WrongPaymentException;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Subscription;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Core\PaymentTypeService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\RecordingSourcesGatewayType;
use Tests\Fixtures\Gateway\SettlingSourcesGatewayType;
use Tests\Fixtures\Gateway\StripeAccountStub;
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

    /** The provider may have taken a saved payment whose answer was lost. */
    #[TestWith([23, '', true])]
    #[TestWith([23, '-cus_1', true])]
    #[TestWith([25, '', false])]
    #[TestWith([25, '-cus_1', false])]
    public function test_a_saved_payment_without_an_answer_is_waited_for_as_long_as_a_page(int $hours, string $account, bool $expected): void
    {
        $invoice = $this->createInvoice();
        $invoice->attachMetadata('saved_payment_attempt_stripe', now()->getTimestampMs().$account);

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
        $this->fakeStripePaymentIntent(0, status: 'processing');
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

    /** A voucher is paid later, or never, like a transfer: until then, the customer can pay another way. */
    #[TestWith(['requires_action', false])]
    #[TestWith(['requires_payment_method', false])]
    #[TestWith(['canceled', false])]
    #[TestWith(['processing', true])]
    #[TestWith(['succeeded', true])]
    #[TestWith(['no answer', true])]
    public function test_only_a_payment_that_the_customer_made_is_waited_for(string $status, bool $taken): void
    {
        $this->createGateway('stripe');
        $invoice = $this->onPaymentPage();
        $status === 'no answer' ? ApiRequestor::setHttpClient(new StripeAccountStub) : $this->fakeStripePaymentIntent(0, status: $status);

        $this->postStripeEvent(['payment_status' => 'unpaid', 'amount_subtotal' => 10000, 'amount_total' => 10000, 'currency' => 'eur', 'payment_intent' => 'pi_test_proof', 'metadata' => ['invoice_id' => $invoice->id, 'invoice_uuid' => $invoice->uuid, 'shop' => config('app.url')]])->assertOk();

        $this->assertSame([$taken, Invoice::STATUS_PENDING], [$invoice->fresh()->hasPaymentTaken(), $invoice->fresh()->status]);
    }

    public function test_a_debit_accepted_on_the_payment_page_outlives_it(): void
    {
        $this->createGateway('stripe');
        $this->fakeStripePaymentIntent(0, status: 'processing');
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

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_end_of_a_former_payment_leaves_the_last_one_under_way(bool $taken): void
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(['external_id' => 'tr_last']);
        $taken ? SavedPaymentService::recordTaken($invoice, 'mollie', 'tr_last') : InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'mollie']);

        $this->mollieTells($invoice, 'expired');

        $this->assertSame([true, 'tr_last'], [$invoice->fresh()->isBeingPaid(), $invoice->fresh()->external_id]);
    }

    /** Its history tells it once, and only while the invoice can be paid. */
    #[TestWith([false, 1])]
    #[TestWith([true, 0])]
    public function test_a_page_the_provider_ends_is_no_longer_waited_for(bool $closed, int $told): void
    {
        $this->createGateway('mollie');
        $invoice = $this->createInvoice(['external_id' => 'tr_proof']);
        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'mollie']);
        $closed && $invoice->cancel();

        $this->mollieTells($invoice, 'failed');

        $this->assertSame([$closed, $told], [$invoice->isBeingPaid(), $invoice->logs()->where('status', InvoiceLog::FAILED_INVOICE)->count()]);
    }

    /** The customer opens the page again, then leaves it: the bank still has their first answer. */
    public function test_a_page_left_later_leaves_the_debit_under_way(): void
    {
        $invoice = $this->createInvoice();
        SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');
        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);

        $invoice->recordPaymentLeft('stripe');

        $this->assertTrue($invoice->isBeingPaid());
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
        $this->fakeStripePaymentIntent(0, status: 'processing');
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

    /** Closed meanwhile, an invoice waits for no payment: staff read of this one once it is confirmed. */
    public function test_a_debit_accepted_on_a_closed_invoice_is_not_waited_for(): void
    {
        $this->createGateway('mollie');
        $invoice = $this->onPaymentPage();
        $invoice->cancel();

        $this->mollieTells($invoice, 'pending');

        $this->assertFalse($invoice->logs()->where('context->external_id', 'tr_proof')->exists());
    }

    /** An extension asks it before it changes what the customer owes. A payment that staff check is no longer on its way. */
    public function test_an_extension_knows_that_a_payment_is_on_its_way(): void
    {
        $invoice = $this->onPaymentPage();
        $this->assertFalse($invoice->hasPaymentInProgress());

        SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');
        $this->assertTrue($invoice->hasPaymentInProgress());

        InvoiceLog::log($invoice, InvoiceLog::FAILED_INVOICE, ['gateway' => 'stripe', 'external_id' => 'pi_1']);
        $invoice->recordMismatchedPayment('pi_2', 1, 'USD', 'stripe');
        $this->assertFalse($invoice->hasPaymentInProgress());
    }

    /** A payment is recorded, and an invoice closed, by whoever holds that invoice: each one reads what the other stored. */
    #[TestWith(['payment taken', 'free'])]
    #[TestWith(['closed for its service', 'lock in share mode'])]
    #[TestWith(['closed unless paid', 'lock in share mode'])]
    public function test_a_payment_taken_and_a_closing_wait_for_each_other(string $change, string $read): void
    {
        $service = $this->service(10);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        $steps = [];
        DB::listen(function ($query) use (&$steps) {
            if (preg_match('/^select .* from `(invoices|invoice_logs)` .*?(for update|lock in share mode)?$/', $query->sql, $read)) {
                $steps[] = $read[1].' '.($read[2] ?? 'free');
            } elseif (str_starts_with($query->sql, 'insert into `invoice_logs`')) {
                $steps[] = 'written';
            }
        });

        match ($change) {
            'payment taken' => SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1'),
            'closed for its service' => $invoice->stopBilling($service),
            'closed unless paid' => $invoice->cancelUnlessPaid(),
        };

        $before = array_slice($steps, 0, (int) array_search('written', $steps, true));
        $this->assertSame('invoices for update', $before[0]);
        $this->assertSame(['invoice_logs '.$read], array_values(array_unique(preg_grep('/^invoice_logs/', $before))));
    }

    #[TestWith(['cancel', true, Invoice::STATUS_PENDING])]
    #[TestWith(['delete', true, Invoice::STATUS_PENDING])]
    #[TestWith(['cancel', false, Invoice::STATUS_CANCELLED])]
    #[TestWith(['delete', false, null])]
    public function test_the_purge_keeps_an_invoice_whose_payment_was_taken(string $purge, bool $taken, ?string $status): void
    {
        Setting::updateSettings(['remove_pending_invoice' => 3, 'remove_pending_invoice_type' => $purge, 'billing_mode' => 'proforma']);
        $invoice = $this->createInvoice();
        $this->travel(4)->days();
        $taken && SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');

        $this->artisan('clientxcms:invoice-delete')->assertSuccessful();

        $this->assertSame($status, Invoice::find($invoice->id)?->status);
    }

    /** One of its two services ends before the bank confirms the debit: the other one is renewed. */
    #[TestWith(['expired'])]
    #[TestWith(['deleted'])]
    public function test_the_end_of_a_service_keeps_an_invoice_whose_payment_was_taken(string $end): void
    {
        Setting::updateSettings(['remove_pending_invoice_type' => 'delete', 'billing_mode' => 'proforma']);
        [$ended, $other] = [$this->service(10), $this->service(30)];
        $other->update(['customer_id' => $ended->customer_id]);
        $invoice = ServiceService::createRenewalInvoice($ended->fresh(), 'monthly');
        $invoice->addService($other->fresh());
        SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');

        $end === 'expired' ? $ended->fresh()->expire(true) : $ended->fresh()->delete();

        $this->assertSame([Invoice::STATUS_PENDING, 40.0], [$invoice->fresh()->status, (float) $invoice->fresh()->total]);
        $invoice->fresh()->complete();
        $this->artisan('invoices:delivery')->run();
        $this->assertEquals($other->expires_at->addMonth(), $other->fresh()->expires_at);
    }

    /** Nothing else is billed there: the invoice still waits for the bank once the service is gone. */
    public function test_the_deletion_of_a_service_keeps_its_invoice_whose_payment_was_taken(): void
    {
        Setting::updateSettings(['remove_pending_invoice_type' => 'delete', 'billing_mode' => 'proforma']);
        $service = $this->service(10);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');

        $service->fresh()->delete();

        $this->assertSame(Invoice::STATUS_PENDING, Invoice::find($invoice->id)?->status);
    }

    /** Both were paid: each one gives its period. */
    public function test_a_renewal_whose_payment_was_taken_stays_due_when_its_period_is_paid_on_another_invoice(): void
    {
        $service = $this->service(10, 2);
        $upgrade = InvoiceService::createInvoiceFromUpgrade($service, $this->product(30));
        InvoiceLog::log($upgrade, InvoiceLog::PAY_INVOICE, ['gateway' => 'paypal']);
        $renewal = ServiceService::createRenewalInvoice($service->fresh(), 'monthly');
        SavedPaymentService::recordTaken($renewal, 'stripe', 'pi_1');

        $upgrade->fresh()->complete();
        $this->artisan('invoices:delivery')->run();

        $this->assertSame([Invoice::STATUS_PAID, Invoice::STATUS_PENDING], [$upgrade->fresh()->status, $renewal->fresh()->status]);
    }

    public function test_staff_cannot_take_a_renewal_off_an_invoice_whose_payment_was_taken(): void
    {
        $service = $this->service(10);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');

        $this->performAdminAction('POST', route('admin.services.renew', $service), ['billing' => 'monthly', 'invoice_id' => 'none'])->assertSessionHas('error', __('provisioning.admin.services.renewals.being_paid'));

        $this->assertSame([Invoice::STATUS_PENDING, $invoice->id, 1], [$invoice->fresh()->status, $service->fresh()->invoice_id, $service->serviceRenewals()->count()]);
    }

    /** Its period is billed there, whatever is asked for meanwhile. */
    #[TestWith(['renewal', 'monthly', 'taken'])]
    #[TestWith(['renewal', 'quarterly', 'taken'])]
    #[TestWith(['renewal', 'quarterly', 'taken after a refusal'])]
    #[TestWith(['renewal', 'quarterly', 'checked by staff'])]
    #[TestWith(['upgrade', 'monthly', 'taken'])]
    public function test_a_period_whose_payment_was_taken_is_not_billed_again(string $bills, string $asked, string $payment): void
    {
        $service = $this->service(10, 2);
        $invoice = $bills === 'renewal' ? ServiceService::createRenewalInvoice($service, 'monthly') : InvoiceService::createInvoiceFromUpgrade($service, $this->product(30));
        $payment === 'taken after a refusal' && $invoice->fresh()->fail();
        $payment === 'checked by staff' ? $invoice->recordMismatchedPayment('pi_1', 1, 'USD', 'stripe') : SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');

        $again = ServiceService::createRenewalInvoice($service->fresh(), $asked);

        $this->assertSame([$invoice->id, 1], [$again->id, Invoice::count()]);
        $this->assertSame($invoice->id, $service->fresh()->invoice_id);
    }

    /** The card of the subscription is not charged for a period that the customer already paid. */
    #[TestWith(['renewal'])]
    #[TestWith(['upgrade'])]
    public function test_the_automatic_payment_waits_for_the_payment_already_taken(string $bills): void
    {
        $service = $this->service(10, 2);
        $invoice = $bills === 'renewal' ? ServiceService::createRenewalInvoice($service, 'monthly') : InvoiceService::createInvoiceFromUpgrade($service, $this->product(30));
        SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');
        $this->artisan('services:renewals')->run();
        $this->assertSame($invoice->id, $service->fresh()->invoice_id);

        $debits = $this->debitsOfTheAutomaticPayment($service, RecordingSourcesGatewayType::class);

        $this->assertSame([[], 1, Invoice::STATUS_PENDING], [$debits, Invoice::count(), $invoice->fresh()->status]);
        $this->assertNull($service->fresh()->getMetadata('renewal_tries'));
    }

    /** Whatever the customer opens next, the payment already taken is the only one. */
    #[TestWith(['page', 'taken'])]
    #[TestWith(['page of the same gateway', 'taken'])]
    #[TestWith(['page', 'checked by staff'])]
    #[TestWith(['balance page', 'taken'])]
    #[TestWith(['balance page opened before', 'taken'])]
    #[TestWith(['balance', 'taken'])]
    #[TestWith(['balance', 'checked by staff'])]
    #[TestWith(['renew button', 'taken'])]
    #[TestWith(['cycle asked for', 'taken'])]
    #[TestWith(['client API page', 'taken'])]
    #[TestWith(['client API balance', 'taken'])]
    public function test_a_customer_pays_once_while_a_payment_is_confirmed(string $asked, string $payment): void
    {
        $this->withoutVite();
        Setting::updateSettings(['allow_add_balance_to_invoices' => true]);
        array_map($this->createGateway(...), ['stripe', 'mollie', 'balance']);
        GatewayService::forgotAvailable();
        $service = $this->service(24);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        $service->customer->update(['balance' => 100]);
        $payment === 'checked by staff' ? $invoice->recordMismatchedPayment('pi_1', 1, 'USD', 'stripe') : SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1');
        $reason = __($payment === 'checked by staff' ? 'store.checkout.payment_to_check' : 'store.checkout.payment_in_progress');
        str_starts_with($asked, 'client API') ? $this->withToken($service->customer->createToken('api', ['client-api'])->plainTextToken) : $this->actingAs($service->customer);

        $answer = match ($asked) {
            'page' => $this->get(route('front.invoices.pay', [$invoice, 'mollie'])),
            'page of the same gateway' => $this->get(route('front.invoices.pay', [$invoice, 'stripe'])),
            'balance page' => $this->get(route('front.invoices.pay', [$invoice, 'balance'])),
            'balance page opened before' => $this->get(route('gateways.return', [$invoice, 'balance'])),
            'balance' => $this->post(route('front.invoices.balance', $invoice), ['amount' => 24]),
            'renew button' => $this->get(route('front.services.renew', [$service, 'mollie'])),
            'cycle asked for' => $this->post(route('front.services.billing', $service), ['billing' => 'monthly', 'gateway' => 'mollie', 'pay' => 1]),
            'client API page' => $this->postJson('/api/client/invoices/'.$invoice->uuid.'/pay/mollie'),
            'client API balance' => $this->postJson('/api/client/invoices/'.$invoice->uuid.'/balance', ['amount' => 24]),
        };

        str_starts_with($asked, 'client API') ? $answer->assertStatus(400)->assertJson(['error' => $reason]) : $answer->assertRedirect()->assertSessionHas('error', $reason);
        $this->assertSame([100.0, Invoice::STATUS_PENDING, 0], [(float) $service->customer->fresh()->balance, $invoice->fresh()->status, $invoice->logs()->where('status', InvoiceLog::PAY_INVOICE)->count()]);
        $this->assertTrue($invoice->fresh()->complete(allowClosed: true));
    }

    #[TestWith(['taken'])]
    #[TestWith(['checked by staff'])]
    public function test_the_page_of_the_invoice_tells_that_its_payment_waits(string $payment): void
    {
        $this->withoutVite();
        $service = $this->service(24);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        $payment === 'taken' ? SavedPaymentService::recordTaken($invoice, 'stripe', 'pi_1') : $invoice->recordMismatchedPayment('pi_1', 1, 'USD', 'stripe');

        $page = $this->actingAs($service->customer)->get(route('front.invoices.show', $invoice));
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        $page->assertOk()->assertSee(__($payment === 'taken' ? 'store.checkout.payment_in_progress' : 'store.checkout.payment_to_check'));
    }

    /** The bank can answer between the click and the debit of the balance. */
    public function test_the_balance_is_kept_when_a_payment_is_taken_at_the_same_time(): void
    {
        $service = $this->service(24);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly');
        $service->customer->update(['balance' => 100]);
        $invoice = $invoice->fresh();
        $taken = false;
        DB::listen(function ($query) use (&$taken, $invoice) {
            if (! $taken && preg_match('/^select .* from `invoices` .* for update$/', $query->sql)) {
                $taken = true;
                SavedPaymentService::recordTaken(Invoice::find($invoice->id), 'stripe', 'pi_1');
            }
        });

        $this->assertFalse($invoice->addBalance(24));

        $this->assertSame([true, 100.0], [$taken, (float) $service->customer->fresh()->balance]);
    }

    /** Only a customer chooses to pay an upgrade: the automatic payment does not take the place of the debit they accepted. */
    public function test_the_automatic_payment_never_charges_an_upgrade_again(): void
    {
        $service = $this->service(10, 2);
        $upgrade = InvoiceService::createInvoiceFromUpgrade($service, $this->product(30));
        SavedPaymentService::recordTaken($upgrade, RecordingSourcesGatewayType::UUID, 'pay_1');
        $service->fresh()->update(['invoice_id' => $upgrade->id]);

        $this->assertSame([[], 1], [$this->debitsOfTheAutomaticPayment($service, SettlingSourcesGatewayType::class), Invoice::count()]);
    }

    /** The bank was asked for the next period already: the upgrade bills the days left only. */
    public function test_an_upgrade_leaves_out_the_period_whose_payment_was_taken(): void
    {
        $service = $this->service(10, 2);
        SavedPaymentService::recordTaken(ServiceService::createRenewalInvoice($service, 'monthly'), 'stripe', 'pi_1');

        $upgrade = InvoiceService::createInvoiceFromUpgrade($service->fresh(), $this->product(30));

        $this->assertSame(['upgrade'], $upgrade->items()->pluck('type')->all());
    }

    public function test_an_upgrade_whose_payment_was_taken_is_not_asked_for_twice(): void
    {
        $service = $this->service(10, 20);
        SavedPaymentService::recordTaken(InvoiceService::createInvoiceFromUpgrade($service, $this->product(30)), 'stripe', 'pi_1');

        $this->assertThrows(fn () => InvoiceService::createInvoiceFromUpgrade($service->fresh(), $this->product(50)), WrongPaymentException::class, __('client.alerts.service_upgrade_awaited'));
    }

    /** @return array<int, float> */
    private function debitsOfTheAutomaticPayment(Service $service, string $gateway): array
    {
        app(PaymentTypeService::class)->add($gateway::UUID, $gateway);
        $this->createGateway($gateway::UUID);
        GatewayService::forgotAvailable();
        RecordingSourcesGatewayType::$debits = [];
        Subscription::createOrUpdateForService($service->fresh(), 'src_'.$service->customer_id)->update(['billing_day' => now()->day]);

        $this->artisan('services:notify-expiration')->assertSuccessful();

        return RecordingSourcesGatewayType::$debits;
    }

    private function product(int $price): Product
    {
        $product = $this->createProductModel('active', 10, ['monthly' => $price, 'quarterly' => $price * 3]);
        PricingService::forgot();

        return $product;
    }

    private function service(int $price, int $daysLeft = 6): Service
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, prices: []);
        $service->update(['billing' => 'monthly', 'product_id' => $this->product($price)->id, 'expires_at' => now()->addDays($daysLeft)->startOfMinute()]);

        return $service->fresh();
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
