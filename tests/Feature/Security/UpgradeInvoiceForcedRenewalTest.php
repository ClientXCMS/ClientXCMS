<?php

namespace Tests\Feature\Security;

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
 * An upgrade asked in the last days of a period also bills the next period. A service that already has a
 * pending renewal row made this fail half-way: an invoice of 0.00 holding a renewal line was left to pay.
 */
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

    private function freeRenewalInvoices(): \Illuminate\Support\Collection
    {
        return Invoice::where('customer_id', $this->customer->id)->where('total', 0)->get()
            ->filter(fn (Invoice $invoice) => $invoice->canPay() && $invoice->items()->where('type', 'renewal')->exists());
    }

    public function test_an_upgrade_in_the_last_days_of_the_first_period_leaves_no_free_renewal_to_pay(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $expiresAt = $service->fresh()->expires_at;
        $this->assertSame(1, ServiceRenewals::where('service_id', $service->id)->where('status', ServiceRenewals::STATUS_PENDING)->count());

        $response = $this->upgrade($service);

        foreach ($this->freeRenewalInvoices() as $free) {
            $this->pay($free);
        }
        $this->assertEquals($expiresAt, $service->fresh()->expires_at, 'the service was renewed for free');
        $response->assertSessionMissing('error');
        $invoice = Invoice::where('customer_id', $this->customer->id)->latest('id')->first();
        $this->assertEqualsCanonicalizing(['renewal', 'upgrade'], $invoice->items->pluck('type')->all());
        $this->assertGreaterThan(50, (float) $invoice->total);

        $this->pay($invoice);

        $service = Service::find($service->id);
        $this->assertSame($this->big->id, $service->product_id);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->expires_at);
        $this->assertEqualsWithDelta(100 - 5 - (float) $invoice->total, (float) $this->customer->fresh()->balance, 0.001);
    }

    public function test_an_upgrade_during_a_trial_leaves_no_free_renewal_to_pay(): void
    {
        $service = $this->orderedService();
        $service->update(['trial_ends_at' => now()->addDays(10)->startOfMinute(), 'expires_at' => now()->addDays(10)->startOfMinute()]);

        $this->upgrade($service)->assertSessionMissing('error');

        $this->assertCount(0, $this->freeRenewalInvoices());
        $invoice = Invoice::where('customer_id', $this->customer->id)->latest('id')->first();
        $this->assertEqualsWithDelta(50, (float) $invoice->total, 0.001);
    }

    public function test_an_upgrade_that_is_only_asked_leaves_the_renewal_as_it_was(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->artisan('services:renewals')->run();
        $renewal = Invoice::findOrFail($service->fresh()->invoice_id);
        $row = ServiceRenewals::where('invoice_id', $renewal->id)->firstOrFail();

        $this->upgrade($service)->assertSessionMissing('error');
        $this->artisan('services:renewals')->run();

        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);
        $this->assertSame($renewal->id, $service->fresh()->invoice_id);
        $this->assertSame(ServiceRenewals::STATUS_PENDING, $row->fresh()->status);
        $this->assertSame($renewal->id, ServiceService::createRenewalInvoice(Service::find($service->id), 'monthly')->id, 'the renew button still gives the renewal');

        // The renewal is paid: it is the upgrade, priced for the days that were left, that gives way.
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;
        $this->pay($renewal);
        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
    }

    public function test_the_renewal_of_the_same_period_is_cancelled_once_the_upgrade_is_paid(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $expiresAt = $service->fresh()->expires_at;
        $renewal = ServiceService::createRenewalInvoice(Service::find($service->id), 'monthly');
        $this->upgrade($service)->assertSessionMissing('error');
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;

        $this->pay($upgrade);
        $this->pay($renewal);

        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->assertEquals($expiresAt->copy()->addMonth(), $service->fresh()->expires_at);
        $this->assertSame(ServiceRenewals::STATUS_PAID, ServiceRenewals::where('invoice_id', $upgrade->id)->firstOrFail()->status);
        $this->assertSame('service_renewed', InvoiceLog::where('invoice_id', $renewal->id)->where('status', InvoiceLog::OUTDATED_INVOICE)->firstOrFail()->context['reason']);
    }

    public function test_an_automatic_payment_never_buys_the_upgrade(): void
    {
        $service = $this->orderedService();
        $service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->upgrade($service)->assertSessionMissing('error');
        $upgrade = Upgrade::where('service_id', $service->id)->firstOrFail()->invoice;
        // Earlier versions gave the pending renewal and the link of the service to the invoice of the upgrade.
        ServiceRenewals::where('service_id', $service->id)->where('status', ServiceRenewals::STATUS_PENDING)->delete();
        ServiceRenewals::where('invoice_id', $upgrade->id)->update(['status' => ServiceRenewals::STATUS_PENDING]);
        $service->fresh()->update(['invoice_id' => $upgrade->id]);
        app(PaymentTypeService::class)->add(RecordingSourcesGatewayType::UUID, RecordingSourcesGatewayType::class);
        Gateway::create(['uuid' => RecordingSourcesGatewayType::UUID, 'name' => 'Recording', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        Cache::forget('payment_methods_'.$this->customer->id);
        RecordingSourcesGatewayType::$debits = [];
        Subscription::createOrUpdateForService($service->fresh(), 'src_'.$this->customer->id)->update(['billing_day' => now()->day]);

        $this->artisan('services:notify-expiration')->run();

        $this->assertSame([5.0], array_values(RecordingSourcesGatewayType::$debits));
        $this->assertSame(Invoice::STATUS_PENDING, $upgrade->fresh()->status);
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

    public function test_a_half_built_invoice_left_by_an_earlier_version_cannot_be_paid_for_nothing(): void
    {
        $service = $this->orderedService();
        $invoice = Invoice::create(['customer_id' => $this->customer->id, 'due_date' => now()->addDays(7), 'currency' => 'USD', 'status' => 'pending', 'invoice_number' => 'HALF-1', 'notes' => '']);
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
