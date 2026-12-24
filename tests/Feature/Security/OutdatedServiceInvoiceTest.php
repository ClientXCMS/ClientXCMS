<?php

namespace Tests\Feature\Security;

use App\Events\Core\Invoice\InvoiceCompleted;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Renewal and upgrade invoices are priced for the service as it is on that day. Once the service has been
 * renewed or upgraded they would sell the expensive plan at the price of the cheap one.
 */
class OutdatedServiceInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $small;

    private Product $big;

    private Service $service;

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
            'allow_add_balance_to_invoices' => true,
        ]);
        foreach (['balance', 'bank_transfert'] as $uuid) {
            Gateway::updateOrCreate(['uuid' => $uuid], ['name' => $uuid, 'status' => 'active', 'minimal_amount' => 0]);
        }
        \App\Services\Store\GatewayService::forgotAvailable();
        $this->small = $this->createProductModel('active', 10, ['monthly' => 5, 'annually' => 50]);
        $this->big = $this->createProductModel('active', 10, ['monthly' => 50, 'annually' => 500]);
        $this->big->update(['sort_order' => 2]);
        $this->customer = Customer::factory()->create(['balance' => 1000]);
        $this->customer->markEmailAsVerified();
        $service = $this->createServiceModel($this->customer->id, 'active', []);
        $service->update(['product_id' => $this->small->id, 'billing' => 'monthly', 'expires_at' => now()->addDays(20)->startOfMinute()]);
        PricingService::forgot();
        $this->service = Service::find($service->id);
    }

    private function upgradeInvoice(): Invoice
    {
        $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $this->service->uuid, 'product' => $this->big->id]))->assertSessionMissing('error');

        return Upgrade::where('service_id', $this->service->id)->latest('id')->firstOrFail()->invoice;
    }

    private function yearlyRenewalInvoice(): Invoice
    {
        $this->actingAs($this->customer)
            ->post(route('front.services.billing', ['service' => $this->service]), ['billing' => 'annually', 'pay' => 1, 'gateway' => 'bank_transfert'])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        return Invoice::findOrFail($this->service->fresh()->invoice_id);
    }

    private function payWithBalance(Invoice $invoice): void
    {
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']));
        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $invoice->uuid, 'gateway' => 'balance']));
    }

    private function deliver(): void
    {
        $this->artisan('invoices:delivery')->run();
    }

    private function balance(): float
    {
        return (float) $this->customer->fresh()->balance;
    }

    public function test_an_unpaid_upgrade_is_cancelled_once_the_service_is_renewed(): void
    {
        $upgrade = $this->upgradeInvoice();
        $renewal = $this->yearlyRenewalInvoice();
        $this->assertEqualsWithDelta(50, (float) $renewal->total, 0.001);
        $this->payWithBalance($renewal);

        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);

        $this->payWithBalance($upgrade);
        $this->deliver();

        $this->assertSame($this->small->id, $this->service->fresh()->product_id);
        $this->assertEqualsWithDelta(950, $this->balance(), 0.001);
    }

    public function test_an_unpaid_renewal_is_cancelled_as_soon_as_the_upgrade_is_paid(): void
    {
        $renewal = $this->yearlyRenewalInvoice();
        $this->service->fresh()->update(['billing' => 'monthly']);
        $expiresAt = $this->service->fresh()->expires_at;
        $upgrade = $this->upgradeInvoice();
        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status, 'an upgrade that is not paid changes nothing');

        $this->payWithBalance($upgrade);

        // The delivery run has not passed yet: the cheap year must not be payable in the meantime.
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->payWithBalance($renewal);
        $this->deliver();
        $service = $this->service->fresh();
        $this->assertSame($this->big->id, $service->product_id);
        $this->assertEquals($expiresAt, $service->expires_at);
    }

    public function test_a_renewal_asked_before_the_paid_upgrade_is_delivered_has_the_price_of_the_new_product(): void
    {
        $this->payWithBalance($this->upgradeInvoice());
        $renewal = $this->yearlyRenewalInvoice();
        $this->assertEqualsWithDelta(500, (float) $renewal->total, 0.001);

        $this->deliver();

        $this->assertSame($this->big->id, $this->service->fresh()->product_id);
        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status, 'priced for the new product: it stays payable');
        $this->payWithBalance($renewal);
        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
    }

    public function test_an_upgrade_by_staff_without_invoice_cancels_the_renewal_of_the_old_product(): void
    {
        $renewal = $this->yearlyRenewalInvoice();

        ServiceService::upgradeService($this->service->fresh(), $this->big, 'no_invoice');

        $this->assertSame($this->big->id, $this->service->fresh()->product_id);
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $this->assertNull($this->service->fresh()->invoice_id);
    }

    public function test_an_outdated_renewal_left_by_an_earlier_version_is_refused_before_payment(): void
    {
        $renewal = $this->yearlyRenewalInvoice();
        // Lines written by earlier versions do not name the product they were priced for.
        InvoiceItem::where('invoice_id', $renewal->id)->toBase()->update(['data' => json_encode(['months' => 12, 'billing' => 'annually'])]);
        Upgrade::create(['customer_id' => $this->customer->id, 'service_id' => $this->service->id, 'old_product_id' => $this->small->id, 'new_product_id' => $this->big->id, 'upgraded' => true]);
        $this->service->fresh()->update(['product_id' => $this->big->id]);
        $expiresAt = $this->service->fresh()->expires_at;

        $this->payWithBalance($renewal);
        $this->actingAs($this->customer)->post(route('front.invoices.balance', ['invoice' => $renewal]), ['amount' => '50']);

        $this->assertSame(Invoice::STATUS_PENDING, $renewal->fresh()->status);
        $this->assertEquals($expiresAt, $this->service->fresh()->expires_at);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001);
        $this->actingAs($this->customer)->get(route('front.invoices.show', $renewal))->assertOk()->assertSee(__('client.invoices.outdated'));
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        $this->assertSame(1, InvoiceLog::where('invoice_id', $renewal->id)->where('status', InvoiceLog::OUTDATED_INVOICE)->count());

        // The service is no longer held by it: one click on renew is enough, at the price of the new product.
        $this->actingAs($this->customer)->get(route('front.services.renew', ['service' => $this->service->uuid, 'gateway' => 'balance']))->assertSessionMissing('error');
        $this->assertEqualsWithDelta(500, (float) Invoice::findOrFail($this->service->fresh()->invoice_id)->total, 0.001);
    }

    public function test_an_outdated_upgrade_left_by_an_earlier_version_is_refused_when_the_customer_comes_back_from_the_gateway(): void
    {
        $upgrade = $this->upgradeInvoice();
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $upgrade, 'gateway' => 'balance']))->assertRedirect();
        $this->travel(1)->minutes();
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $renewal->complete();
        // As an earlier version left it: still open although the service has been renewed since.
        Invoice::whereKey($upgrade->id)->update(['status' => Invoice::STATUS_PENDING]);

        $this->actingAs($this->customer)->get(route('gateways.return', ['invoice' => $upgrade->uuid, 'gateway' => 'balance']))->assertSessionHas('error');

        $this->assertSame(Invoice::STATUS_PENDING, $upgrade->fresh()->status);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001);
    }

    public function test_the_other_upgrades_asked_are_cancelled_once_one_of_them_is_delivered(): void
    {
        $first = $this->upgradeInvoice();
        $second = $this->upgradeInvoice();
        $this->assertSame(Invoice::STATUS_PENDING, $first->fresh()->status);

        $this->payWithBalance($second);
        $this->deliver();

        $this->assertSame($this->big->id, $this->service->fresh()->product_id);
        $this->assertSame(Invoice::STATUS_CANCELLED, $first->fresh()->status);
    }

    public function test_a_second_upgrade_cannot_be_paid_while_the_first_waits_for_its_delivery(): void
    {
        $bigger = $this->createProductModel('active', 10, ['monthly' => 60, 'annually' => 600]);
        $bigger->update(['sort_order' => 3]);
        $first = $this->upgradeInvoice();
        $same = $this->upgradeInvoice();
        $other = InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $bigger);

        $this->payWithBalance($first);
        foreach ([$same, $other] as $invoice) {
            $this->payWithBalance($invoice);
            $this->assertFalse(Invoice::find($invoice->id)->complete());
            $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        }
        $this->deliver();

        $this->assertSame($this->big->id, $this->service->fresh()->product_id);
        $this->assertEqualsWithDelta(1000 - (float) $first->total, $this->balance(), 0.001);
    }

    public function test_an_upgrade_priced_for_another_billing_cycle_is_refused(): void
    {
        $upgrade = $this->upgradeInvoice();
        $switch = fn (string $billing) => $this->actingAs($this->customer)->post(route('front.services.billing', ['service' => $this->service]), ['billing' => $billing])->assertSessionHasNoErrors();

        $switch('annually');
        $this->payWithBalance($upgrade);
        $this->assertSame(Invoice::STATUS_PENDING, $upgrade->fresh()->status);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001);

        $switch('monthly');
        $this->payWithBalance($upgrade);
        $this->assertSame(Invoice::STATUS_PAID, $upgrade->fresh()->status);
    }

    public function test_an_upgrade_is_refused_as_soon_as_the_renewal_is_paid_even_if_it_is_not_applied_yet(): void
    {
        $upgrade = $this->upgradeInvoice();
        $renewal = $this->yearlyRenewalInvoice();
        $this->service->fresh()->update(['billing' => 'monthly']);
        // Paid, while its effects (documents, mails, server) are still running or have failed.
        Invoice::whereKey($renewal->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);

        $this->payWithBalance($upgrade);
        $this->assertFalse(Invoice::find($upgrade->id)->complete(), 'a payment confirmed by a provider at that moment is not applied either');

        event(new InvoiceCompleted($renewal->fresh()));
        $this->deliver();
        $this->assertSame($this->small->id, $this->service->fresh()->product_id);
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
        $this->assertEqualsWithDelta(1000, $this->balance(), 0.001);
    }

    public function test_an_old_upgrade_that_failed_does_not_set_the_price_of_the_renewals(): void
    {
        $middle = $this->createProductModel('active', 10, ['monthly' => 20]);
        $failed = InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $middle);
        Invoice::whereKey($failed->id)->update(['status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
        $this->assertEqualsWithDelta(20, (float) $this->appendedRenewalPrice(), 0.001, 'about to be delivered');

        // Staff gave up on it and changed the product by hand.
        $this->service->fresh()->update(['product_id' => $this->big->id]);

        $this->assertEqualsWithDelta(50, (float) $this->appendedRenewalPrice(), 0.001);
    }

    private function appendedRenewalPrice(): float
    {
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $price = (float) $renewal->total;
        $renewal->cancel();

        return $price;
    }

    public function test_a_suspended_service_gets_a_new_renewal_when_its_upgrade_is_paid(): void
    {
        $renewal = ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
        $upgrade = $this->upgradeInvoice();
        $this->travel(21)->days();
        $this->artisan('services:expire')->run();
        $this->assertSame(Service::STATUS_SUSPENDED, $this->service->fresh()->status);

        $this->payWithBalance($upgrade);
        $this->deliver();

        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
        $new = Invoice::findOrFail($this->service->fresh()->invoice_id);
        $this->assertEqualsWithDelta(50, (float) $new->total, 0.001);
        $this->payWithBalance($new);
        $this->assertSame(Service::STATUS_ACTIVE, $this->service->fresh()->status);
    }

    public function test_an_invoice_shared_with_other_lines_stays_open_but_is_no_longer_payable(): void
    {
        $other = $this->createServiceModel($this->customer->id, 'active', []);
        $other->update(['product_id' => $this->small->id, 'billing' => 'monthly', 'expires_at' => now()->addDays(5), 'invoice_id' => null]);
        $shared = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');
        foreach ([$this->service, $other] as $service) {
            InvoiceService::appendServiceOnExistingInvoice($service->fresh(), $shared);
            $service->fresh()->update(['invoice_id' => $shared->id]);
        }
        $shared->addCustomProduct(['name' => 'Migration', 'description' => 'x', 'quantity' => 1, 'unit_price_ttc' => 80, 'unit_setup_ttc' => 0]);
        $shared = Invoice::find($shared->id);
        $shared->recalculate();
        $shared->update(['status' => Invoice::STATUS_PENDING]);
        $this->actingAs($this->customer)->post(route('front.services.billing', ['service' => $this->service]), ['billing' => 'annually', 'pay' => 1, 'gateway' => 'balance'])
            ->assertSessionHas('error', __('client.invoices.service_on_shared_invoice', ['number' => $shared->identifier()]));
        $this->service->fresh()->update(['billing' => 'monthly']);

        $this->payWithBalance($this->upgradeInvoice());
        $this->deliver();
        $balance = $this->balance();

        $this->assertSame(Invoice::STATUS_PENDING, $shared->fresh()->status);
        $this->actingAs($this->customer)->get(route('front.invoices.pay', ['invoice' => $shared, 'gateway' => 'balance']))->assertSessionHas('error', __('client.invoices.outdated'));
        $this->assertEqualsWithDelta($balance, $this->balance(), 0.001);
        $log = InvoiceLog::where('invoice_id', $shared->id)->where('status', InvoiceLog::OUTDATED_INVOICE)->sole();
        $this->assertSame(['reason' => 'service_upgraded', 'service_id' => $this->service->id], $log->context);

        // Both services can be invoiced again on their own.
        $this->artisan('services:renewals')->run();
        $this->assertEqualsWithDelta(5, (float) Invoice::findOrFail($other->fresh()->invoice_id)->total, 0.001);
    }

    public function test_the_invoices_of_another_service_are_left_alone(): void
    {
        $other = $this->createServiceModel($this->customer->id, 'active', []);
        $other->update(['product_id' => $this->small->id, 'billing' => 'monthly', 'expires_at' => now()->addDays(20)]);
        $otherUpgrade = InvoiceService::createInvoiceFromUpgrade(Service::find($other->id), $this->big);

        $this->payWithBalance($this->yearlyRenewalInvoice());

        $this->assertSame(Invoice::STATUS_PENDING, $otherUpgrade->fresh()->status);
    }

    public function test_money_received_for_a_cancelled_invoice_is_written_in_its_history(): void
    {
        $upgrade = $this->upgradeInvoice();
        $upgrade->fresh()->cancel(false);

        $late = Invoice::find($upgrade->id);
        $late->external_id = 'pi_late';
        $late->complete();
        $late->complete();

        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
        $logs = InvoiceLog::where('invoice_id', $upgrade->id)->where('status', InvoiceLog::PAYMENT_IGNORED)->get();
        $this->assertCount(1, $logs);
        $this->assertSame('pi_late', $logs->first()->context['external_id']);
        $this->assertStringNotContainsString('payment_ignored', __('admin.invoices.show.logs.statuses.payment_ignored'));
    }
}
