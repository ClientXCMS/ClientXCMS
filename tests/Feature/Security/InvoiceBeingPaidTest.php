<?php

namespace Tests\Feature\Security;

use App\Exceptions\PaymentRefusedException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Core\PaymentTypeService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Tests\Fixtures\Gateway\RecordingSourcesGatewayType;
use Tests\TestCase;

/**
 * An invoice that holds money, or whose direct debit is on its way, is never cancelled behind the back of the customer:
 * an upgrade or a change of cycle is refused until that payment is settled. A renewal never waits for an upgrade.
 */
class InvoiceBeingPaidTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $big;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->withoutVite();
        Setting::updateSettings(['billing_mode' => 'proforma', 'store_vat_enabled' => false, 'store_currency' => 'USD', 'add_setupfee_on_upgrade' => 'false', 'allow_add_balance_to_invoices' => true]);
        app(PaymentTypeService::class)->add(RecordingSourcesGatewayType::UUID, RecordingSourcesGatewayType::class);
        foreach (['balance', RecordingSourcesGatewayType::UUID] as $uuid) {
            Gateway::updateOrCreate(['uuid' => $uuid], ['name' => $uuid, 'status' => 'active', 'minimal_amount' => 0]);
        }
        GatewayService::forgotAvailable();
        $small = $this->createProductModel('active', 10, ['monthly' => 50, 'annually' => 500]);
        $this->big = $this->createProductModel('active', 10, ['monthly' => 60, 'annually' => 600]);
        $this->big->update(['sort_order' => 2]);
        $this->customer = Customer::factory()->create(['balance' => 1000]);
        $this->customer->markEmailAsVerified();
        Cache::forget('payment_methods_'.$this->customer->id);
        $service = $this->createServiceModel($this->customer->id, 'active', []);
        $service->update(['product_id' => $small->id, 'billing' => 'monthly', 'expires_at' => now()->addDays(6)->startOfMinute()]);
        PricingService::forgot();
        $this->service = Service::find($service->id);
    }

    private function renewal(): Invoice
    {
        return ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
    }

    private function startDebit(Invoice $invoice): void
    {
        $this->actingAs($this->customer)->post(route('front.payment-methods.pay', $invoice), ['paymentmethod' => 'src_'.$this->customer->id])->assertSessionHas('success');
    }

    private function payInstalment(Invoice $invoice): void
    {
        $this->actingAs($this->customer)->post(route('front.invoices.balance', ['invoice' => $invoice]), ['amount' => '30'])->assertSessionMissing('error');
        $this->assertEqualsWithDelta(970, $this->balance(), 0.001);
    }

    private function payWithBalance(Invoice $invoice): \Illuminate\Testing\TestResponse
    {
        $response = $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']));
        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'balance']));

        return $response;
    }

    private function askUpgrade(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $this->service->uuid, 'product' => $this->big->id]));
    }

    private function balance(): float
    {
        return (float) $this->customer->fresh()->balance;
    }

    private function refusal(Invoice $invoice): string
    {
        return __('client.invoices.service_being_paid', ['number' => $invoice->fresh()->identifier()]);
    }

    public function test_an_upgrade_or_a_change_of_cycle_waits_for_the_debit_of_the_renewal(): void
    {
        $renewal = $this->renewal();
        $this->startDebit($renewal);
        $expiresAt = $this->service->fresh()->expires_at;

        $this->askUpgrade()->assertSessionHas('error', $this->refusal($renewal));
        $this->assertDatabaseCount('upgrades', 0);
        $this->actingAs($this->customer)->post(route('front.services.billing', ['service' => $this->service]), ['billing' => 'annually', 'pay' => 1, 'gateway' => 'balance'])
            ->assertSessionHas('error', $this->refusal($renewal));
        $this->assertSame('monthly', $this->service->fresh()->billing);

        // Days later the provider confirms the debit.
        $this->travel(4)->days();
        $this->assertTrue(Invoice::find($renewal->id)->complete());
        $this->assertEquals($expiresAt->copy()->addMonth(), $this->service->fresh()->expires_at);
        $this->askUpgrade()->assertSessionMissing('error');
    }

    public function test_staff_are_told_why_an_upgrade_cannot_be_invoiced_during_a_debit(): void
    {
        $renewal = $this->renewal();
        $renewal->markPaymentInProgress('debit_1');

        $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $this->service]), ['product_id' => $this->big->id, 'type' => 'invoice'])
            ->assertSessionHas('error', $this->refusal($renewal));
    }

    public function test_an_upgrade_asked_before_the_debit_is_not_payable_during_it(): void
    {
        $renewal = $this->renewal();
        $this->askUpgrade()->assertSessionMissing('error');
        $upgrade = Upgrade::latest('id')->first()->invoice;
        $this->startDebit($renewal);

        $this->payWithBalance($upgrade)->assertSessionHas('error', $this->refusal($renewal));
        $this->assertFalse(Invoice::find($upgrade->id)->addBalance(5));
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001);

        // The debit fails: the customer is free again.
        $renewal->fresh()->clearPaymentInProgress('debit_'.$renewal->id);
        $this->payWithBalance($upgrade);
        $this->assertSame(Invoice::STATUS_PAID, $upgrade->fresh()->status);
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
    }

    /** The service must go on running, whatever happens to the upgrade. */
    public function test_a_renewal_does_not_wait_for_the_debit_of_the_upgrade(): void
    {
        $this->askUpgrade();
        $upgrade = Upgrade::latest('id')->first()->invoice;
        $this->startDebit($upgrade);
        $renewal = $this->renewal();
        $expiresAt = $this->service->fresh()->expires_at;

        $this->payWithBalance($renewal)->assertSessionMissing('error');

        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
        $this->assertEquals($expiresAt->copy()->addMonth(), $this->service->fresh()->expires_at);
        $this->assertSame(Invoice::STATUS_PENDING, $upgrade->fresh()->status, 'its money is on its way');

        // Priced for the days that were left before the renewal: the debit buys nothing, staff find it.
        $debited = Invoice::find($upgrade->id);
        $debited->external_id = 'debit_'.$upgrade->id;
        $this->assertFalse($debited->complete());
        $this->artisan('invoices:delivery')->run();
        $this->assertNotSame($this->big->id, $this->service->fresh()->product_id);
        $this->assertSame(1, $upgrade->logs()->where('status', 'payment_ignored')->count());
    }

    public function test_a_yearly_renewal_does_not_wait_for_the_upgrade_and_leaves_it_out_of_date(): void
    {
        $this->askUpgrade();
        $upgrade = Upgrade::latest('id')->first()->invoice;
        $this->startDebit($upgrade);
        $switch = fn (array $data) => $this->actingAs($this->customer)->post(route('front.services.billing', ['service' => $this->service]), $data);

        // Only changing the cycle can wait; changing it with a renewal cannot.
        $switch(['billing' => 'annually'])->assertSessionHas('error', $this->refusal($upgrade));
        $switch(['billing' => 'annually', 'pay' => 1, 'gateway' => 'balance'])->assertSessionMissing('error');
        $renewal = Invoice::findOrFail($this->service->fresh()->invoice_id);
        $this->assertEqualsWithDelta(500, (float) $renewal->total, 0.001);
        $this->payWithBalance($renewal);
        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);

        $this->payWithBalance($upgrade);
        $this->assertFalse(Invoice::find($upgrade->id)->complete());
        $this->assertEqualsWithDelta(500, $this->balance(), 0.001);
    }

    public function test_a_renewal_does_not_wait_for_an_upgrade_partly_paid_with_the_balance(): void
    {
        $this->big->pricing()->update(['monthly' => 500]);
        PricingService::forgot();
        $this->askUpgrade();
        $upgrade = Upgrade::latest('id')->first()->invoice;
        $this->payInstalment($upgrade);
        $renewal = $this->renewal();

        $this->payWithBalance($renewal)->assertSessionMissing('error');

        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
        $this->assertEqualsWithDelta(950, $this->balance(), 0.001, 'the instalment is back');
    }

    public function test_an_automatic_renewal_does_not_wait_for_the_upgrade(): void
    {
        $this->askUpgrade();
        $upgrade = Upgrade::latest('id')->first()->invoice;
        $this->startDebit($upgrade);
        $renewal = $this->renewal();
        RecordingSourcesGatewayType::$debits = [];

        \App\Models\Billing\Subscription::createOrUpdateForService($this->service->fresh(), 'src_'.$this->customer->id)->tryRenew();

        $this->assertSame([$renewal->id => 50.0], RecordingSourcesGatewayType::$debits);
    }

    public function test_a_payment_never_confirmed_stops_blocking_the_service(): void
    {
        $this->service->update(['expires_at' => now()->addDays(60)->startOfMinute()]);
        $renewal = $this->renewal();
        $this->startDebit($renewal);

        $this->travel(14)->days();
        $this->askUpgrade()->assertSessionHas('error', $this->refusal($renewal));

        $this->travel(2)->days();
        $this->askUpgrade()->assertSessionMissing('error');
        $upgrade = Upgrade::latest('id')->first()->invoice;
        $this->payWithBalance($upgrade);
        $this->assertSame(Invoice::STATUS_PAID, $upgrade->fresh()->status);
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->assertFalse(Invoice::find($renewal->id)->complete(), 'a very late payment is not applied');
        $this->assertSame(1, $renewal->logs()->where('status', 'payment_ignored')->count());
    }

    public function test_an_upgrade_waits_for_a_renewal_partly_paid_with_the_balance(): void
    {
        $renewal = $this->renewal();
        $this->askUpgrade();
        $upgrade = Upgrade::latest('id')->first()->invoice;
        $this->payInstalment($renewal);

        $this->askUpgrade()->assertSessionHas('error', $this->refusal($renewal));
        $this->payWithBalance($upgrade)->assertSessionHas('error', $this->refusal($renewal));

        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);
        $this->payWithBalance($renewal);
        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
        $this->assertEqualsWithDelta(950, $this->balance(), 0.001);
    }

    public function test_the_instalment_comes_back_when_the_service_ends_or_the_customer_cancels_the_invoice(): void
    {
        $renewal = $this->renewal();
        $this->payInstalment($renewal);
        $this->actingAs($this->customer)->get(route('gateways.cancel', ['invoice' => $renewal->uuid, 'gateway' => 'balance']));
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001);
        $this->assertEqualsWithDelta(0, (float) $renewal->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(50, (float) $renewal->fresh()->total, 0.001);

        $renewal = $this->renewal();
        $this->payInstalment($renewal);
        $this->service->fresh()->cancel('no longer needed', new \DateTime, true);
        $renewal->fresh()->cancelUnpaid();
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001, 'given back once');
    }

    public function test_the_invoice_of_a_debit_in_progress_stays_open_when_the_service_ends(): void
    {
        $renewal = $this->renewal();
        $this->startDebit($renewal);
        $this->actingAs($this->customer)->get(route('gateways.cancel', ['invoice' => $renewal->uuid, 'gateway' => 'balance']))->assertSessionHas('warning');
        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);

        $this->service->fresh()->cancel('no longer needed', new \DateTime, true);
        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);

        $debited = Invoice::find($renewal->id);
        $debited->external_id = 'debit_'.$renewal->id;
        $this->assertFalse($debited->complete());
        $this->assertSame(Service::STATUS_CANCELLED, $this->service->fresh()->status);
        $this->assertSame(1, InvoiceLog::where('invoice_id', $renewal->id)->where('status', InvoiceLog::PAYMENT_IGNORED)->count());
    }

    public function test_the_removal_of_old_invoices_keeps_those_being_paid(): void
    {
        Setting::updateSettings(['remove_pending_invoice' => 3, 'remove_pending_invoice_type' => 'cancel']);
        $debited = $this->renewal();
        $this->startDebit($debited);
        $partlyPaid = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');
        $partlyPaid->update(['status' => Invoice::STATUS_PENDING, 'balance' => 30, 'total' => 20]);
        $plain = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');
        $plain->update(['status' => Invoice::STATUS_PENDING]);
        $this->travel(5)->days();

        $this->artisan('clientxcms:invoice-delete')->run();

        $this->assertSame(Invoice::STATUS_PENDING, $debited->fresh()->status);
        $this->assertSame(Invoice::STATUS_PENDING, $partlyPaid->fresh()->status);
        $this->assertSame(Invoice::STATUS_CANCELLED, $plain->fresh()->status);
    }

    public function test_a_change_of_cycle_does_not_cancel_a_renewal_partly_paid(): void
    {
        $renewal = $this->renewal();
        $this->payInstalment($renewal);

        try {
            ServiceService::createRenewalInvoice($this->service->fresh(), 'annually');
            $this->fail('refused');
        } catch (PaymentRefusedException $e) {
            $this->assertSame($this->refusal($renewal), $e->customerMessage());
        }

        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);
        $this->assertSame($renewal->id, $this->service->fresh()->invoice_id);
    }
}
