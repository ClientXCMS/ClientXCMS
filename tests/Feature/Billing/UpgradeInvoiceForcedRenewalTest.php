<?php

namespace Tests\Feature\Billing;

use App\Mail\Invoice\SubscriptionFailedEmail;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Subscription;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Core\PaymentTypeService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\RecordingSourcesGatewayType;
use Tests\TestCase;

/** An upgrade asked in the last days of a period also bills the next period: its invoice is written in full or not at all. */
class UpgradeInvoiceForcedRenewalTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $small;

    private Product $big;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        Setting::updateSettings([
            'store_vat_enabled' => false,
            'store_currency' => 'USD',
            'minimum_days_to_force_renewal_with_upgrade' => 3,
            'add_setupfee_on_upgrade' => 'false',
        ]);
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        Gateway::updateOrCreate(['uuid' => 'none'], ['name' => 'None', 'status' => 'hidden', 'minimal_amount' => 0]);
        \App\Services\Store\GatewayService::forgotAvailable();
        $this->small = $this->createProductModel('active', 10, ['monthly' => 5]);
        $this->big = $this->createProductModel('active', 10, ['monthly' => 50]);
        $this->big->update(['sort_order' => 2]);
        PricingService::forgot();
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->customer->markEmailAsVerified();
    }

    /** Order through the basket, pay and deliver: the first period leaves a pending renewal row behind. */
    private function orderedService(): Service
    {
        $basket = $this->createBasketForCustomer($this->customer);
        $basket->rows()->create(['product_id' => $this->small->id, 'quantity' => 1, 'billing' => 'monthly', 'currency' => 'USD']);
        $invoice = InvoiceService::createInvoiceFromBasket(Basket::find($basket->id), Gateway::where('uuid', 'balance')->first());
        $this->pay($invoice);

        return Service::where('customer_id', $this->customer->id)->firstOrFail();
    }

    private function pay(Invoice $invoice): void
    {
        $gateway = (float) $invoice->total == 0 ? 'none' : 'balance';
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertRedirect();
        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => $gateway]))->assertRedirect();
        $this->artisan('invoices:delivery')->run();
    }

    private function upgrade(Service $service): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $service->uuid, 'product' => $this->big->id]));
    }

    private function unpricedRenewalInvoices(): \Illuminate\Support\Collection
    {
        return Invoice::where('customer_id', $this->customer->id)->where('total', 0)->get()
            ->filter(fn (Invoice $invoice) => $invoice->canPay() && $invoice->items()->where('type', 'renewal')->exists());
    }

    public function test_an_upgrade_in_the_last_days_of_the_first_period_bills_the_next_one_with_it(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $expiresAt = $service->fresh()->expires_at;
        $this->assertSame(1, ServiceRenewals::where('service_id', $service->id)->where('status', ServiceRenewals::STATUS_PENDING)->count());

        $response = $this->upgrade($service);

        $response->assertSessionMissing('error');
        $this->assertCount(0, $this->unpricedRenewalInvoices());
        $this->assertEquals($expiresAt, $service->fresh()->expires_at);
        $invoice = Invoice::where('customer_id', $this->customer->id)->latest('id')->first();
        $this->assertEqualsCanonicalizing(['renewal', 'upgrade'], $invoice->items->pluck('type')->all());
        $this->assertGreaterThan(50, (float) $invoice->total);

        $this->pay($invoice);

        $service = Service::find($service->id);
        $this->assertSame($this->big->id, $service->product_id);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->expires_at);
        $this->assertEqualsWithDelta(100 - 5 - (float) $invoice->total, (float) $this->customer->fresh()->balance, 0.001);
    }

    public function test_an_upgrade_during_a_trial_bills_the_period_that_follows(): void
    {
        $service = $this->orderedService();
        $service->update(['trial_ends_at' => now()->addDays(10)->startOfMinute(), 'expires_at' => now()->addDays(10)->startOfMinute()]);

        $this->upgrade($service)->assertSessionMissing('error');

        $this->assertCount(0, $this->unpricedRenewalInvoices());
        $invoice = Invoice::where('customer_id', $this->customer->id)->latest('id')->first();
        $this->assertEqualsWithDelta(50, (float) $invoice->total, 0.001);
    }

    public function test_an_upgrade_that_is_only_asked_leaves_a_renewal_being_paid_as_it_was(): void
    {
        $service = $this->orderedService();
        $renewal = $this->renewalBeingPaid($service);
        $row = ServiceRenewals::where('invoice_id', $renewal->id)->firstOrFail();

        $this->upgrade($service)->assertSessionMissing('error');
        $this->artisan('services:renewals')->run();

        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);
        $this->assertSame($renewal->id, $service->fresh()->invoice_id);
        $this->assertSame(ServiceRenewals::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame($renewal->id, ServiceService::createRenewalInvoice(Service::find($service->id), 'monthly')->id, 'the renew button still gives the renewal');
    }

    #[TestWith([ServiceRenewals::STATUS_WITH_UPGRADE])]
    #[TestWith([ServiceRenewals::STATUS_PENDING])]
    public function test_an_automatic_payment_never_buys_the_upgrade(string $row): void
    {
        $service = $this->orderedService();
        $upgrade = $this->linkedUpgrade($service, $row);

        $debits = $this->automaticPayment($service);

        $this->assertSame([5.0], array_values($debits));
        $this->assertArrayNotHasKey($upgrade->id, $debits);
        $this->assertSame([array_key_first($debits)], $this->payableInvoices());
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
        $this->assertSame(1, InvoiceLog::where('invoice_id', $upgrade->id)->where('status', InvoiceLog::CANCEL_INVOICE)->count());
        $this->assertSame($this->small->id, $service->fresh()->product_id);
    }

    /** Only an upgrade that still bills the period paid automatically is closed. */
    #[TestWith([3, Invoice::STATUS_PENDING, Invoice::STATUS_CANCELLED])]
    #[TestWith([3, Invoice::STATUS_FAILED, Invoice::STATUS_CANCELLED])]
    #[TestWith([3, Invoice::STATUS_PAID, Invoice::STATUS_PAID])]
    #[TestWith([0, Invoice::STATUS_PENDING, Invoice::STATUS_PENDING])]
    public function test_an_automatic_payment_closes_the_upgrade_that_bills_the_same_period(int $forcedDays, string $status, string $expected): void
    {
        Setting::updateSettings(['minimum_days_to_force_renewal_with_upgrade' => $forcedDays]);
        $service = $this->orderedService();
        $renewal = $this->renewalBeingPaid($service);
        $this->upgrade($service)->assertSessionMissing('error');
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;
        $upgrade->update(['status' => $status]);
        if ($forcedDays === 0) {
            $upgrade->items()->create(['name' => 'Renewal', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 0, 'unit_price_ttc' => 0, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'renewal', 'related_id' => 0, 'data' => []]);
        }

        $this->assertSame([$renewal->id => 5.0], $this->automaticPayment($service));

        $this->assertSame($expected, $upgrade->fresh()->status);
    }

    public function test_an_automatic_payment_keeps_a_renewal_invoiced_with_the_upgrade_of_another_service(): void
    {
        $service = $this->orderedService();
        $renewal = $this->linkedRenewal($service);
        $renewal->items()->create(['name' => 'Upgrade', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 0, 'unit_price_ttc' => 0, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'upgrade', 'related_id' => 0, 'data' => []]);

        $this->assertSame([$renewal->id => 5.0], $this->automaticPayment($service));

        $this->assertSame([$renewal->id], $this->payableInvoices());
    }

    public function test_the_scheduled_renewal_adds_no_invoice_to_the_upgrade_that_bills_the_same_period(): void
    {
        $service = $this->orderedService();
        $upgrade = $this->linkedUpgrade($service);

        $this->artisan('services:renewals')->run();

        $this->assertSame([$upgrade->id], $this->payableInvoices());
        $this->assertSame($upgrade->id, $service->fresh()->invoice_id);
        $this->assertSame(Invoice::STATUS_PENDING, $upgrade->fresh()->status);
    }

    #[TestWith(['quarterly', Invoice::STATUS_PENDING])]
    #[TestWith(['monthly', Invoice::STATUS_FAILED])]
    public function test_the_scheduled_renewal_is_invoiced_when_the_upgrade_does_not_stand_for_it(string $billing, string $status): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->upgrade($service)->assertSessionMissing('error');
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;
        $upgrade->update(['status' => $status]);
        $service->fresh()->update(['billing' => $billing]);

        $this->artisan('services:renewals')->run();

        $renewal = $service->fresh()->invoice;
        $this->assertSame(['renewal'], $renewal->items->pluck('type')->all());
        $this->assertSame($billing, $renewal->items->first()->data['billing']);
        $this->assertSame([$renewal->id], $this->payableInvoices());
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_renew_button_leaves_one_invoice_to_pay_for_the_period(bool $renewalFirst): void
    {
        $service = $this->orderedService();
        if ($renewalFirst) {
            $renewal = $this->renewalBeingPaid($service);
            $this->upgrade($service)->assertSessionMissing('error');
        } else {
            $this->linkedUpgrade($service);
        }
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;

        $this->renew($service);

        $renewal ??= $service->fresh()->invoice;
        $this->assertSame([$renewal->id], $this->payableInvoices());
        $this->assertSame($renewal->id, $service->fresh()->invoice_id);
        $this->assertEqualsWithDelta(5, (float) $renewal->fresh()->total, 0.001);
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
        $this->assertSame(1, InvoiceLog::where('invoice_id', $upgrade->id)->where('status', InvoiceLog::CANCEL_INVOICE)->count());
        $this->assertSame($this->small->id, $service->fresh()->product_id);
    }

    public function test_the_renew_button_gives_the_same_renewal_each_time(): void
    {
        $service = $this->orderedService();

        $this->renew($service);
        $renewal = $service->fresh()->invoice;
        $this->renew($service);

        $this->assertSame([$renewal->id], $this->payableInvoices());
        $this->assertSame(['renewal'], $renewal->items->pluck('type')->all());
    }

    #[TestWith(['monthly'])]
    #[TestWith(['quarterly'])]
    public function test_an_automatic_payment_takes_the_pending_renewal_of_the_service(string $billing): void
    {
        $service = $this->orderedService();
        $renewal = $this->linkedRenewal($service);
        $service->fresh()->update(['billing' => $billing]);
        $invoices = Invoice::count();

        $this->assertSame([$renewal->id => 5.0], $this->automaticPayment($service));

        $this->assertSame($invoices, Invoice::count());
        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);
    }

    /** @return array<string, array> */
    public static function invoicesOfThePeriod(): array
    {
        return [
            'renewal, failed' => [false, true, fn (Invoice $invoice) => $invoice->fail()],
            'renewal, refunded' => [false, true, fn (Invoice $invoice) => $invoice->update(['status' => Invoice::STATUS_REFUNDED])],
            'upgrade' => [true, true, fn (Invoice $invoice) => null],
            'upgrade, failed' => [true, true, fn (Invoice $invoice) => $invoice->fail()],
            'upgrade next to the renewal' => [true, false, fn (Invoice $invoice) => null],
        ];
    }

    #[DataProvider('invoicesOfThePeriod')]
    public function test_an_automatic_payment_waits_until_staff_checked_a_payment_received_for_the_period(bool $upgrade, bool $linked, \Closure $change): void
    {
        [$service, , $invoice] = $linked ? [$service = $this->orderedService(), null, $upgrade ? $this->linkedUpgrade($service) : $this->linkedRenewal($service)] : $this->renewalThenUpgrade();
        $change($invoice->fresh());
        $invoice->fresh()->recordUnappliedPayment('pi_1', 1, 'USD', 'stripe');
        $before = Invoice::pluck('status', 'id')->all();
        $service->attachMetadata('renewal_tries', 2);

        $this->assertSame([], $this->automaticPayment($service));

        $this->assertSame($before, Invoice::pluck('status', 'id')->all());
        $this->assertSame([false, 2], [$service->fresh()->hasMetadata('renewal_error'), (int) $service->fresh()->getMetadata('renewal_tries')]);

        $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
        $this->artisan('services:notify-expiration')->run();
        $this->assertCount(1, RecordingSourcesGatewayType::$debits);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_payment_checked_during_the_automatic_payment_lets_the_next_one_choose_its_invoice(bool $upgrade): void
    {
        $service = $this->orderedService();
        $invoice = $upgrade ? $this->linkedUpgrade($service) : $this->linkedRenewal($service);
        $invoice->fresh()->recordUnappliedPayment('pi_1', 1, 'USD', 'stripe');
        $service->attachMetadata('renewal_tries', 2);
        RecordingSourcesGatewayType::$onSources = fn () => $invoice->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());

        $this->assertSame([], $this->automaticPayment($service));

        $this->assertFalse(SavedPaymentService::waitsForStaff($invoice), 'staff checked it meanwhile');
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertSame([false, 2], [$service->fresh()->hasMetadata('renewal_error'), (int) $service->fresh()->getMetadata('renewal_tries')]);
        Notification::assertNotSentTo($this->customer, SubscriptionFailedEmail::class);

        $this->artisan('services:notify-expiration')->run();
        $this->assertSame([$service->fresh()->invoice_id => 5.0], RecordingSourcesGatewayType::$debits);
        $this->assertSame($upgrade ? Invoice::STATUS_CANCELLED : Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    #[TestWith([Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_CANCELLED])]
    public function test_an_invoice_closed_by_staff_during_the_automatic_payment_is_not_a_refused_one(string $status): void
    {
        $service = $this->orderedService();
        $invoice = $this->linkedRenewal($service);
        $invoice->fresh()->recordUnappliedPayment('pi_1', 1, 'USD', 'stripe');
        RecordingSourcesGatewayType::$onSources = fn () => $status === Invoice::STATUS_PAID ? $invoice->fresh()->complete(allowClosed: true) : $invoice->fresh()->cancel();

        $this->assertSame([], $this->automaticPayment($service));

        $this->assertSame([$status, false], [$invoice->fresh()->status, $service->fresh()->hasMetadata('renewal_error')]);
    }

    public function test_a_paid_period_still_to_deliver_is_not_a_renewal_that_waits_for_staff(): void
    {
        $service = $this->orderedService();
        $renewal = $this->linkedRenewal($service);
        $renewal->update(['status' => Invoice::STATUS_PAID]);
        $renewal->recordUnappliedPayment('pi_1', 5, 'USD', 'stripe');
        $service->attachMetadata('renewal_tries', 2);

        $this->assertSame([], $this->automaticPayment($service));

        $this->assertStringContainsString('already billed by invoice '.$renewal->id, (string) $service->fresh()->getMetadata('renewal_error'));
        $this->assertSame(3, (int) $service->fresh()->getMetadata('renewal_tries'));
    }

    public function test_an_automatic_payment_follows_a_delivered_period_whose_second_payment_is_being_checked(): void
    {
        $service = $this->orderedService();
        $renewal = $this->linkedRenewal($service);
        $this->pay($renewal);
        $renewal->fresh()->recordUnappliedPayment('pi_1', 5, 'USD', 'stripe');
        $service->fresh()->update(['invoice_id' => $renewal->id]);

        $this->assertCount(1, $this->automaticPayment($service));
    }

    public function test_a_failed_renewal_whose_payment_is_being_checked_is_given_again(): void
    {
        $service = $this->orderedService();
        $renewal = $this->linkedRenewal($service);
        $renewal->fail();
        $renewal->recordUnappliedPayment('pi_1', 1, 'USD', 'stripe');
        $renew = fn () => ServiceService::createRenewalInvoice(Service::find($service->id), 'monthly')->id;

        $this->assertSame([$renewal->id, $renewal->id], [$renew(), $service->fresh()->invoice_id]);

        $renewal->logs()->whereIn('status', InvoiceLog::PAYMENTS_TO_CHECK)->sole()->markAsChecked($this->createAdminModel());
        $this->assertNotSame($renewal->id, $renew());
    }

    public function test_the_scheduled_renewal_is_a_failed_upgrade_whose_payment_is_being_checked(): void
    {
        $service = $this->orderedService();
        $upgrade = $this->linkedUpgrade($service);
        $upgrade->fail();
        $upgrade->recordUnappliedPayment('pi_1', 1, 'USD', 'stripe');

        $this->assertSame($upgrade->id, ServiceService::createScheduledRenewalInvoice(Service::find($service->id))->id);
    }

    #[TestWith([Invoice::STATUS_DRAFT, false])]
    #[TestWith([Invoice::STATUS_PAID, false])]
    #[TestWith([Invoice::STATUS_PAID, true])]
    public function test_an_automatic_payment_leaves_a_period_already_invoiced_as_it_is(string $status, bool $upgrade): void
    {
        $service = $this->orderedService();
        $linked = $upgrade ? $this->linkedUpgrade($service) : $this->linkedRenewal($service);
        $linked->update(['status' => $status]);
        $invoices = Invoice::count();

        $this->assertSame([], $this->automaticPayment($service));

        $this->assertSame($invoices, Invoice::count());
        $this->assertSame($linked->id, $service->fresh()->invoice_id);
        $this->assertSame($status, $linked->fresh()->status);
    }

    public function test_a_renewal_added_by_staff_to_a_draft_leaves_the_upgrade_open(): void
    {
        $service = $this->orderedService();
        $upgrade = $this->linkedUpgrade($service);
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');

        ServiceService::createRenewalInvoice($service->fresh(), 'monthly', InvoiceService::APPEND_SERVICE, $draft->id);

        $this->assertSame(1, $draft->items()->where('type', 'renewal')->count());
        $this->assertSame([$upgrade->id], $this->payableInvoices());
    }

    /** The renewal is invoiced first, then the upgrade is asked: paying one of them settles the period. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_period_billed_on_two_invoices_is_paid_once(bool $renewalFirst): void
    {
        [$service, $renewal, $upgrade] = $this->renewalThenUpgrade();
        [$paid, $other] = $renewalFirst ? [$renewal, $upgrade] : [$upgrade, $renewal];
        $expiresAt = $service->fresh()->expires_at;

        $this->pay($paid);
        $this->pay($other);

        $this->assertSame(Invoice::STATUS_PAID, $paid->fresh()->status);
        $this->assertSame(Invoice::STATUS_CANCELLED, $other->fresh()->status);
        $this->assertSame(1, InvoiceLog::where('invoice_id', $other->id)->where('status', InvoiceLog::CANCEL_INVOICE)->count());
        $this->assertSame([], $this->payableInvoices());
        $this->assertEqualsWithDelta(100 - 5 - (float) $paid->total, (float) $this->customer->fresh()->balance, 0.001);
        $service = Service::find($service->id);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->expires_at);
        $this->assertSame($renewalFirst ? $this->small->id : $this->big->id, $service->product_id);
        $this->assertNull($service->invoice_id);
    }

    #[TestWith([true, 'client.invoices.period_already_paid_upgrade'])]
    #[TestWith([false, 'client.invoices.period_already_paid'])]
    public function test_the_customer_reads_why_the_other_invoice_is_closed(bool $renewalFirst, string $message): void
    {
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();
        [$paid, $other] = $renewalFirst ? [$renewal, $upgrade] : [$upgrade, $renewal];
        $this->pay($paid);

        $this->get(route('front.invoices.show', $other))->assertOk()->assertSee(__($message));
        $this->get(route('front.invoices.show', $paid))->assertOk()->assertDontSee(__($message));
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        $this->get(route('front.invoices.pay', ['invoice' => $other, 'gateway' => 'balance']))->assertSessionHas('error', __($message));
        $this->post(route('front.invoices.balance', $other), ['amount' => 1])->assertSessionHas('error', __($message));

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $token = $this->customer->createToken('test')->plainTextToken;
        $this->withToken($token)->postJson('/api/client/invoices/'.$other->uuid.'/pay/balance')->assertStatus(400)->assertJson(['error' => __($message)]);
        $this->withToken($token)->postJson('/api/client/invoices/'.$other->uuid.'/balance', ['amount' => 1])->assertStatus(400)->assertJson(['error' => __($message)]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_saved_card_is_not_charged_for_a_period_already_paid(bool $renewalFirst): void
    {
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();
        [$paid, $other] = $renewalFirst ? [$renewal, $upgrade] : [$upgrade, $renewal];
        $this->pay($paid);
        $this->useRecordingGateway();

        $this->actingAs($this->customer)->post(route('front.payment-methods.pay', $other), ['paymentmethod' => 'src_'.$this->customer->id])->assertSessionHas('error');

        $this->assertSame([], RecordingSourcesGatewayType::$debits);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_no_automatic_payment_follows_a_period_paid_by_the_customer(bool $renewalFirst): void
    {
        [$service, $renewal, $upgrade] = $this->renewalThenUpgrade();
        $this->pay($renewalFirst ? $renewal : $upgrade);

        $this->assertSame([], $this->automaticPayment($service));
    }

    public function test_an_automatic_payment_confirmed_later_settles_the_period(): void
    {
        [$service, $renewal, $upgrade] = $this->renewalThenUpgrade();
        $expiresAt = $service->fresh()->expires_at;
        $this->assertSame([$renewal->id => 5.0], $this->automaticPayment($service));

        $renewal->fresh()->complete();
        $this->pay($upgrade);

        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->fresh()->expires_at);
        $this->assertSame($this->small->id, $service->fresh()->product_id);
    }

    public function test_one_upgrade_is_paid_when_several_were_asked(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->upgrade($service)->assertSessionMissing('error');
        InvoiceLog::log(Upgrade::where('service_id', $service->id)->firstOrFail()->invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->upgrade($service)->assertSessionMissing('error');
        [$first, $second] = Upgrade::where('service_id', $service->id)->orderBy('id')->get()->map->invoice->all();
        $second->update(['status' => Invoice::STATUS_FAILED]);

        $this->pay($first);

        $this->assertSame([], $this->payableInvoices());
        $this->assertSame(Invoice::STATUS_CANCELLED, $second->fresh()->status);
    }

    public function test_what_the_customer_put_on_the_closed_invoice_goes_back_to_the_balance(): void
    {
        Setting::updateSettings(['billing_mode' => 'proforma']);
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();
        $this->assertTrue($renewal->fresh()->addBalance(2));
        $this->assertEqualsWithDelta(93, (float) $this->customer->fresh()->balance, 0.001);

        $this->pay($upgrade);

        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->assertEqualsWithDelta(95 - (float) $upgrade->total, (float) $this->customer->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(0, (float) $renewal->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(5, (float) $renewal->fresh()->total, 0.001);
    }

    #[TestWith([Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    #[TestWith([Invoice::STATUS_DRAFT])]
    public function test_a_payment_leaves_an_invoice_that_waits_for_nothing_as_it_is(string $status): void
    {
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();
        Invoice::whereKey($renewal->id)->update(['status' => $status]);

        $this->pay($upgrade);

        $this->assertSame($status, $renewal->fresh()->status);
        $this->assertSame(0, InvoiceLog::where('invoice_id', $renewal->id)->where('status', InvoiceLog::CANCEL_INVOICE)->count());
    }

    public function test_a_payment_leaves_the_renewal_of_another_service_open(): void
    {
        [$service, , $upgrade] = $this->renewalThenUpgrade();
        $other = $this->createServiceModel($this->customer->id);
        $other->update(['currency' => 'USD', 'billing' => 'monthly', 'product_id' => $this->small->id, 'expires_at' => now()->addDays(2)]);
        $otherRenewal = ServiceService::createRenewalInvoice($other->fresh(), 'monthly');

        $this->pay($upgrade);

        $this->assertSame([$otherRenewal->id], $this->payableInvoices());
        $this->assertSame($otherRenewal->id, $other->fresh()->invoice_id);
    }

    public function test_an_upgrade_that_does_not_bill_the_next_period_leaves_its_renewal_open(): void
    {
        Setting::updateSettings(['minimum_days_to_force_renewal_with_upgrade' => 0]);
        [$service, $renewal, $upgrade] = $this->renewalThenUpgrade();
        $expiresAt = $service->fresh()->expires_at;
        $this->assertSame(['upgrade'], $upgrade->items->pluck('type')->all());

        $this->pay($upgrade);

        $this->assertSame([$renewal->id], $this->payableInvoices());
        $this->assertEquals($expiresAt, $service->fresh()->expires_at);
    }

    public function test_a_period_delivered_by_the_scheduled_task_settles_it_too(): void
    {
        [$service, $renewal, $upgrade] = $this->renewalThenUpgrade();
        Invoice::whereKey($upgrade->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()->subMinutes(3)]);

        $this->artisan('invoices:delivery')->run();

        $this->assertNotNull($upgrade->items()->where('type', 'renewal')->first()->delivered_at);
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
    }

    public function test_a_renewal_delivered_by_staff_before_its_payment_stays_open(): void
    {
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();

        $renewal->items()->where('type', 'renewal')->first()->tryDeliver();

        $this->assertSame([$renewal->id], $this->payableInvoices());
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
    }

    /** Written by staff or taken from a quote, an invoice can bill several services: the rest of it stays due as it was agreed. */
    #[TestWith(['renewal'])]
    #[TestWith(['upgrade'])]
    #[TestWith(['custom_item'])]
    public function test_an_invoice_that_also_bills_something_else_stays_as_it_is(string $type): void
    {
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();
        $other = $this->createServiceModel($this->customer->id);
        $related = match ($type) {
            'renewal' => $other->id,
            'upgrade' => Upgrade::create(['service_id' => $other->id, 'old_product_id' => $this->small->id, 'new_product_id' => $this->big->id, 'customer_id' => $this->customer->id])->id,
            'custom_item' => \App\Models\Billing\CustomItem::create(['name' => 'Setup', 'description' => ''])->id,
        };
        \App\Models\Billing\InvoiceItem::withoutEvents(fn () => $renewal->items()->create(['name' => 'Agreed', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 7, 'unit_price_ttc' => 7, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => $type, 'related_id' => $related, 'data' => ['months' => 1, 'billing' => 'monthly']]));
        $other->update(['invoice_id' => $renewal->id]);
        $total = (float) $renewal->fresh()->total;

        $this->pay($upgrade);

        $this->assertSame([$renewal->id], $this->payableInvoices());
        $this->assertSame($renewal->id, $other->fresh()->invoice_id);
        $this->assertEqualsWithDelta($total, (float) $renewal->fresh()->total, 0.001);
        $this->assertSame(0, $renewal->items()->whereNotNull('cancelled_at')->count());
    }

    public function test_an_option_of_the_service_does_not_keep_its_renewal_open(): void
    {
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();
        \App\Models\Billing\InvoiceItem::withoutEvents(fn () => $renewal->items()->create(['name' => 'Option', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 0, 'unit_price_ttc' => 0, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'config_option', 'related_id' => 0, 'parent_id' => $renewal->items->first()->id, 'data' => []]));

        $this->pay($upgrade);

        $this->assertSame([], $this->payableInvoices());
    }

    /** A reseller gets a period before paying it. */
    public function test_a_period_delivered_before_its_payment_stays_due_when_the_next_one_is_paid(): void
    {
        $service = $this->orderedService();
        $delivered = $this->linkedRenewal($service);
        $delivered->items()->where('type', 'renewal')->first()->tryDeliver();
        ServiceRenewals::where('invoice_id', $delivered->id)->update(['status' => ServiceRenewals::STATUS_PAID]);
        $next = InvoiceService::createInvoiceFromService(Service::find($service->id));

        $this->pay($next);

        $this->assertSame(Invoice::STATUS_PAID, $next->fresh()->status);
        $this->assertSame([$delivered->id], $this->payableInvoices());
    }

    /** Staff note there a payment made elsewhere, a quote the discount that was agreed. */
    public function test_an_invoice_partly_settled_another_way_stays_open(): void
    {
        [, $renewal, $upgrade] = $this->renewalThenUpgrade();
        $renewal->update(['balance' => 2]);

        $this->pay($upgrade);

        $this->assertSame([$renewal->id], $this->payableInvoices());
        $this->assertEqualsWithDelta(2, (float) $renewal->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(95 - (float) $upgrade->total, (float) $this->customer->fresh()->balance, 0.001);
    }

    /** @return array{0: Service, 1: Invoice, 2: Invoice} */
    private function renewalThenUpgrade(): array
    {
        $service = $this->orderedService();
        $renewal = $this->renewalBeingPaid($service);
        $this->upgrade($service)->assertSessionMissing('error');

        return [$service, $renewal, Upgrade::where('service_id', $service->id)->firstOrFail()->invoice];
    }

    private function renew(Service $service): void
    {
        $this->actingAs($this->customer)->get(route('front.services.renew', ['service' => $service->uuid, 'gateway' => 'balance']))->assertSessionMissing('error')->assertRedirect();
    }

    private function linkedRenewal(Service $service): Invoice
    {
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->artisan('services:renewals')->run();

        return Invoice::findOrFail($service->fresh()->invoice_id);
    }

    /** Its provider can still confirm the payment: the renewal stays open when an upgrade is asked for. */
    private function renewalBeingPaid(Service $service): Invoice
    {
        $renewal = $this->linkedRenewal($service);
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);

        return $renewal;
    }

    /** The service is linked to its upgrade by the scheduled renewal. Earlier versions also gave it the pending renewal row. */
    private function linkedUpgrade(Service $service, string $row = ServiceRenewals::STATUS_WITH_UPGRADE): Invoice
    {
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->upgrade($service)->assertSessionMissing('error');
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;
        ServiceRenewals::where('service_id', $service->id)->where('status', ServiceRenewals::STATUS_PENDING)->delete();
        ServiceRenewals::where('invoice_id', $upgrade->id)->update(['status' => $row]);
        $this->artisan('services:renewals')->run();
        $this->assertSame($upgrade->id, $service->fresh()->invoice_id);

        return $upgrade;
    }

    /** @return array<int, int> */
    private function payableInvoices(): array
    {
        return Invoice::where('customer_id', $this->customer->id)->get()->filter->canPay()->pluck('id')->values()->all();
    }

    private function useRecordingGateway(): void
    {
        app(PaymentTypeService::class)->add(RecordingSourcesGatewayType::UUID, RecordingSourcesGatewayType::class);
        Gateway::create(['uuid' => RecordingSourcesGatewayType::UUID, 'name' => 'Recording', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        Cache::forget('payment_methods_'.$this->customer->id);
        RecordingSourcesGatewayType::$debits = [];
    }

    protected function tearDown(): void
    {
        RecordingSourcesGatewayType::$onSources = null;
        parent::tearDown();
    }

    /** @return array<int, float> the totals debited, by invoice id */
    private function automaticPayment(Service $service): array
    {
        $this->useRecordingGateway();
        Subscription::createOrUpdateForService($service->fresh(), 'src_'.$this->customer->id)->update(['billing_day' => now()->day]);

        $this->artisan('services:notify-expiration')->run();

        return RecordingSourcesGatewayType::$debits;
    }

    public function test_an_upgrade_that_fails_leaves_no_invoice(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $invoices = Invoice::count();
        \App\Models\Billing\InvoiceItem::creating(function ($item) {
            throw_if($item->type === 'upgrade', new \RuntimeException('upgrade line refused'));
        });

        $this->upgrade($service)->assertSessionHas('error');

        $this->assertSame($invoices, Invoice::count());
        $this->assertDatabaseCount('upgrades', 0);
    }

    public function test_a_renewal_that_fails_leaves_no_invoice(): void
    {
        $service = $this->orderedService();
        $invoices = Invoice::count();
        \App\Models\Billing\InvoiceItem::creating(function ($item) {
            throw_if($item->type === 'renewal', new \RuntimeException('renewal line refused'));
        });

        $this->assertThrows(fn () => InvoiceService::createInvoiceFromService($service), \RuntimeException::class);

        $this->assertSame($invoices, Invoice::count());
    }

    public function test_a_renewal_line_is_only_added_to_an_invoice_with_its_period(): void
    {
        $service = $this->orderedService();
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');

        // The first period of the service still holds the pending place.
        $this->assertThrows(fn () => $draft->addService($service), \App\Exceptions\WrongPaymentException::class);

        $this->assertSame(0, $draft->items()->count());
    }

    public function test_a_cancelled_upgrade_releases_the_period_it_billed(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->upgrade($service)->assertSessionMissing('error');
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;
        $this->assertSame(1, ServiceRenewals::where('invoice_id', $upgrade->id)->count());

        $upgrade->cancel();

        $this->assertSame(0, ServiceRenewals::where('invoice_id', $upgrade->id)->count());
        $this->assertSame(1, ServiceRenewals::where('service_id', $service->id)->where('status', ServiceRenewals::STATUS_PENDING)->count());
    }

    public function test_an_invoice_whose_total_does_not_match_its_renewal_line_stays_pending(): void
    {
        $service = $this->orderedService();
        $invoice = Invoice::create(['customer_id' => $this->customer->id, 'due_date' => now()->addDays(7), 'currency' => 'USD', 'status' => 'pending', 'invoice_number' => 'STORED-1', 'notes' => '']);
        $invoice->items()->create(['name' => 'Renewal', 'description' => '', 'quantity' => 1, 'unit_price_ht' => 50, 'unit_price_ttc' => 50, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'type' => 'renewal', 'related_id' => $service->id, 'data' => ['months' => 1, 'billing' => 'monthly']]);
        $expiresAt = $service->fresh()->expires_at;

        $this->pay($invoice->fresh());

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertEquals($expiresAt, $service->fresh()->expires_at);
    }

    public function test_a_renewal_that_really_costs_nothing_is_still_paid(): void
    {
        $service = $this->orderedService();
        $this->small->pricing()->update(['monthly' => 0]);
        PricingService::forgot();
        $invoice = ServiceService::createRenewalInvoice(Service::find($service->id), 'monthly');
        $this->assertEquals(0, (float) $invoice->total);
        $expiresAt = $service->fresh()->expires_at;

        $this->pay($invoice);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->fresh()->expires_at);
    }
}
