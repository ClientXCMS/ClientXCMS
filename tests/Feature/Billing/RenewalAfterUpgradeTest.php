<?php

namespace Tests\Feature\Billing;

use App\DTO\Store\UpgradeDTO;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use App\Services\Store\TaxesService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\SetsEnvironment;
use Tests\TestCase;

/** Once an upgrade is paid and delivered, the next period of the service is due at the price of its new product. */
class RenewalAfterUpgradeTest extends TestCase
{
    use RefreshDatabase;
    use SetsEnvironment;

    private Customer $customer;

    /** @var array<int, Product> by monthly price */
    private array $products = [];

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->putEnvironment(['STORE_FIXED_VAT_RATE' => null, 'STORE_VAT_COUNTRY' => null]);
        Notification::fake();
        Storage::fake('local');
        $this->withoutVite();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'proforma', 'minimum_days_to_force_renewal_with_upgrade' => 3, 'add_setupfee_on_upgrade' => 'false']);
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        foreach ([5, 10, 15] as $price) {
            $this->products[$price] = $this->createProductModel('active', 10, ['weekly' => $price, 'monthly' => $price, 'quarterly' => $price * 3, 'annually' => $price * 10]);
        }
        PricingService::forgot();
        $this->customer = Customer::factory()->create(['balance' => 100, 'country' => 'FR']);
        $this->customer->markEmailAsVerified();
        $this->travelTo(Carbon::parse('2026-01-26 00:00:00'));
        $this->service = $this->createServiceModel($this->customer->id, prices: []);
        $this->service->update(['billing' => 'monthly', 'product_id' => $this->products[10]->id, 'expires_at' => Carbon::parse('2026-02-01 00:00:00')]);
    }

    /** Six days left of 31 are 0.97, five are 0.81, five of a week 3.57 and five of a year 0.67: then comes a period of the new product. A smaller one gives nothing back. */
    #[TestWith(['proforma', 'monthly', '2026-02-01 00:00:00', 15, 0.97, 15, '2026-03-01 00:00:00'])]
    #[TestWith(['invoice', 'monthly', '2026-02-01 00:00:00', 15, 0.97, 15, '2026-03-01 00:00:00'])]
    #[TestWith(['invoice', 'monthly', '2026-01-31 10:00:00', 15, 0.81, 15, '2026-03-03 10:00:00'])]
    #[TestWith(['invoice', 'monthly', '2026-02-01 00:00:00', 5, 0, 5, '2026-03-01 00:00:00'])]
    #[TestWith(['invoice', 'weekly', '2026-01-31 00:00:00', 15, 3.57, 15, '2026-02-07 00:00:00'])]
    #[TestWith(['invoice', 'annually', '2026-01-31 00:00:00', 15, 0.67, 150, '2027-01-31 00:00:00'])]
    public function test_an_upgrade_bills_the_next_period_when_its_renewal_waits_for_a_payment(string $billingMode, string $cycle, string $end, int $product, float $prorata, float $period, string $newEnd): void
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $this->service->update(['billing' => $cycle, 'expires_at' => Carbon::parse($end)]);
        $this->customer->update(['balance' => 500]);
        $renewal = $this->renewal($cycle);

        $upgrade = $this->upgrade($product);

        $this->assertSame([$upgrade->id], $this->payable());
        $this->assertEqualsWithDelta([$period, $prorata, $period + $prorata], [$this->amount($upgrade, 'renewal'), $this->amount($upgrade, 'upgrade'), (float) $upgrade->total], 0.001);
        $this->assertSame(__('client.invoices.replaced_by_upgrade'), $renewal->fresh()->closingReason());
        $this->pay($upgrade);
        $this->assertEquals([$newEnd, $this->products[$product]->id, []], [$this->service->fresh()->expires_at->toDateTimeString(), $this->service->fresh()->product_id, $this->payable()]);
        $this->assertEqualsWithDelta($period, (float) $this->renewal($cycle)->total, 0.001);
    }

    /** Asked for before its renewal is written, an upgrade does not bill it. */
    #[TestWith(['proforma', 15, 0.97])]
    #[TestWith(['invoice', 15, 0.97])]
    #[TestWith(['proforma', 5, 0.0])]
    #[TestWith(['invoice', 5, 0.0])]
    public function test_a_renewal_written_after_the_upgrade_is_due_at_the_price_of_the_new_product(string $billingMode, int $price, float $prorata): void
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $upgrade = $this->upgrade($price);
        $before = $this->renewal();
        $this->assertSame([$prorata, [$upgrade->id, $before->id]], [(float) $upgrade->total, $this->payable()]);

        $this->pay($upgrade);

        $after = $this->service->fresh()->invoice;
        $this->assertSame([$after->id], $this->payable());
        $this->assertNotSame($before->id, $after->id);
        $this->assertEqualsWithDelta($price, (float) $after->total, 0.001);
        $this->assertSame(__('client.invoices.replaced'), $before->fresh()->closingReason());
        $this->assertArrayHasKey('replaces', $after->linkNotices());
        $this->pay($after);
        $this->assertEquals(Carbon::parse('2026-03-01 00:00:00'), $this->service->fresh()->expires_at);
        $this->assertSame([[], $this->products[$price]->id], [$this->payable(), $this->service->fresh()->product_id]);
    }

    public function test_an_upgrade_bills_the_cycle_the_customer_asked_for(): void
    {
        $renewal = $this->renewal('quarterly');
        $this->assertTrue($renewal->addBalance(7));

        $upgrade = $this->upgrade(15);

        $this->assertSame(['quarterly', 45.0], [$upgrade->items->firstWhere('type', 'renewal')->billing(), $this->amount($upgrade, 'renewal')]);
        $this->assertEqualsWithDelta(100, (float) $this->customer->fresh()->balance, 0.001);
        $this->pay($upgrade);
        $this->assertEquals(Carbon::parse('2026-05-01 00:00:00'), $this->service->fresh()->expires_at);
    }

    /** A line can lose the name of its cycle: the period recorded with its invoice still tells it. */
    public function test_an_upgrade_bills_the_cycle_recorded_with_the_renewal(): void
    {
        $renewal = $this->withoutCycle($this->renewal('quarterly'));

        $upgrade = $this->upgrade(15);

        $this->assertSame([['quarterly', 45.0], [$upgrade->id]], [[$upgrade->items->firstWhere('type', 'renewal')->billing(), $this->amount($upgrade, 'renewal')], $this->payable()]);
        $this->assertSame(Invoice::STATUS_CANCELLED, $renewal->fresh()->status);
    }

    #[TestWith([15, 45.0])]
    #[TestWith([10, null])]
    public function test_a_renewal_is_billed_again_for_its_recorded_cycle_when_its_price_changed(int $price, ?float $total): void
    {
        $upgrade = InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $price === 10 ? $this->sameAs($this->products[10]) : $this->products[$price]);
        $before = $this->withoutCycle($this->renewal('quarterly'));

        $this->pay($upgrade);

        $after = $this->service->fresh()->invoice;
        $this->assertSame([[$after->id], $total === null], [$this->payable(), $after->is($before)]);
        $this->assertEqualsWithDelta($total ?? 30, (float) $after->total, 0.001);
    }

    public function test_the_scheduled_renewal_keeps_the_upgrade_that_bills_its_recorded_cycle(): void
    {
        $this->service->update(['billing' => 'quarterly', 'expires_at' => now()->addDays(2)]);
        $upgrade = $this->withoutCycle($this->upgrade(15));

        $this->assertTrue($upgrade->is(ServiceService::createScheduledRenewalInvoice($this->service->fresh())));
    }

    /** The renewal stays due apart, so that its period is not on two invoices. */
    #[TestWith(['being paid'])]
    #[TestWith(['partly settled by staff'])]
    #[TestWith(['cycle the new product is not sold for'])]
    public function test_an_upgrade_leaves_out_a_period_that_stays_due_on_its_renewal(string $state): void
    {
        $renewal = $this->renewal($state === 'cycle the new product is not sold for' ? 'semiannually' : 'monthly');
        match ($state) {
            'being paid' => InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']),
            'partly settled by staff' => $renewal->update(['balance' => 2]),
            default => null,
        };

        $upgrade = $this->upgrade(15);

        $this->assertSame(['upgrade'], $upgrade->items->pluck('type')->all());
        $this->assertSame([$renewal->id, $upgrade->id], $this->payable());
    }

    public function test_another_upgrade_bills_the_period_of_the_one_it_replaces(): void
    {
        $this->renewal();
        $this->upgrade(15);

        $upgrade = $this->upgrade(5);

        $this->assertSame([$upgrade->id], $this->payable());
        $this->assertEqualsWithDelta(5, (float) $upgrade->total, 0.001);
    }

    public function test_an_upgrade_applied_by_staff_changes_the_next_period_too(): void
    {
        $this->renewal();

        ServiceService::upgradeService($this->service->fresh(), $this->products[15], UpgradeDTO::MODE_NO_INVOICE);

        $this->assertSame([$this->service->fresh()->invoice_id], $this->payable());
        $this->assertEqualsWithDelta(15, (float) $this->service->fresh()->invoice->total, 0.001);
    }

    public function test_the_cycle_asked_for_and_what_was_paid_from_the_balance_are_kept(): void
    {
        $upgrade = $this->upgrade(15);
        $this->assertTrue($this->renewal('quarterly')->addBalance(7));

        $this->pay($upgrade);

        $after = $this->service->fresh()->invoice;
        $this->assertSame(['quarterly', 45.0], [$after->items->sole()->billing(), (float) $after->total]);
        $this->assertEqualsWithDelta(100 - 0.97, (float) $this->customer->fresh()->balance, 0.001);
    }

    public function test_a_renewal_whose_price_does_not_change_stays_as_it_is(): void
    {
        $same = $this->createProductModel('active', 10, ['monthly' => 10]);
        PricingService::forgot();
        $renewal = $this->renewal();

        ServiceService::upgradeService($this->service->fresh(), $same, UpgradeDTO::MODE_NO_INVOICE);

        $this->assertSame([[$renewal->id], $same->id], [$this->payable(), $this->service->fresh()->product_id]);
    }

    /** Sixteen days left of 31, or a whole year: the upgrade is the difference with the price agreed for this service, then each period costs the one of the new product. */
    #[TestWith(['monthly', '2026-02-11 00:00:00', 8, 3.61, 15, false])]
    #[TestWith(['monthly', '2026-02-11 00:00:00', 8, 3.61, 15, true])]
    #[TestWith(['annually', '2027-01-26 00:00:00', 80, 70, 150, false])]
    #[TestWith(['annually', '2027-01-26 00:00:00', 80, 70, 150, true])]
    public function test_a_price_agreed_for_a_service_ends_with_its_product(string $cycle, string $end, float $agreed, float $prorata, float $period, bool $taxed): void
    {
        Setting::updateSettings(['store_vat_enabled' => $taxed, 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED]);
        $this->service->update(['billing' => $cycle, 'expires_at' => Carbon::parse($end)]);
        $this->createPriceModel($this->service->id, 'USD', [$cycle => $agreed], 'service');
        PricingService::forgot();
        $this->assertEqualsWithDelta($agreed, $this->service->fresh()->getBillingPrice()->price_ht, 0.001);

        $upgrade = $this->upgrade(15);
        Cache::put('pricing', []);
        $this->pay($upgrade);

        $this->assertFalse(Cache::has('pricing'));
        $this->assertEqualsWithDelta([$prorata, $taxed ? 1.2 : 1], [(float) $upgrade->subtotal, round((float) $upgrade->total / (float) $upgrade->subtotal, 2)], 0.001);
        $renewal = $this->renewal($cycle);
        $this->assertEqualsWithDelta([$period, $period * ($taxed ? 1.2 : 1)], [(float) $renewal->subtotal, (float) $renewal->total], 0.001);
    }

    public function test_the_period_billed_with_an_upgrade_costs_the_same_as_the_next_one(): void
    {
        $this->createPriceModel($this->service->id, 'USD', ['monthly' => 8], 'service');
        PricingService::forgot();
        $this->renewal();

        $upgrade = $this->upgrade(15);
        $this->pay($upgrade);

        // Six days of 31 of the seven between both prices.
        $this->assertEqualsWithDelta([1.35, 15, 15], [$this->amount($upgrade, 'upgrade'), $this->amount($upgrade, 'renewal'), (float) $this->renewal()->total], 0.001);
    }

    /** The price agreed for another service is its own. */
    public function test_an_upgrade_leaves_the_price_of_the_other_services(): void
    {
        $other = $this->createServiceModel($this->customer->id, prices: []);
        $other->update(['billing' => 'monthly', 'product_id' => $this->products[10]->id]);
        $this->createPriceModel($other->id, 'USD', ['monthly' => 8], 'service');
        PricingService::forgot();

        $this->pay($this->upgrade(15));

        $this->assertEqualsWithDelta([8, 15], [$other->fresh()->getBillingPrice()->price_ht, $this->service->fresh()->getBillingPrice()->price_ht], 0.001);
    }

    public function test_a_renewal_being_paid_stays_open(): void
    {
        $renewal = $this->renewal();
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);

        $this->pay($this->upgrade(15));

        $this->assertSame([$renewal->id], $this->payable());
    }

    /** Paid with the upgrade, the next period is not billed a second time while it waits for its delivery. */
    public function test_a_next_period_paid_with_the_upgrade_is_not_billed_again(): void
    {
        $this->travelTo(Carbon::parse('2026-01-30 00:00:00'));
        $renewal = $this->renewal();
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $upgrade = $this->upgrade(15);
        $renewal->logs()->delete();
        $this->assertSame(['renewal', 'upgrade'], $upgrade->items->pluck('type')->all());

        $upgrade->items->firstWhere('type', 'upgrade')->tryDeliver();

        $this->assertSame([$renewal->id, $upgrade->id], $this->payable());
    }

    /** The price of an upgrade is worked out for the current period of the service: once it is renewed, the customer asks for the upgrade again. */
    #[TestWith(['nothing'])]
    #[TestWith(['page opened'])]
    #[TestWith(['saved payment without an answer'])]
    #[TestWith(['debit accepted'])]
    #[TestWith(['checked by staff'])]
    public function test_an_upgrade_asked_for_before_the_renewal_was_paid_is_asked_for_again(string $payment): void
    {
        $upgrade = $this->upgrade(15);
        $renewal = $this->renewal();
        match ($payment) {
            'page opened' => InvoiceLog::log($upgrade, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']),
            'saved payment without an answer' => $upgrade->attachMetadata('saved_payment_attempt_stripe', now()->getTimestampMs()),
            'debit accepted' => SavedPaymentService::recordTaken($upgrade, 'mollie', 'tr_1'),
            'checked by staff' => $upgrade->recordUnappliedPayment('tr_1', 1, 'USD', 'mollie'),
            default => null,
        };

        $this->pay($renewal);

        $upgrade = $upgrade->fresh();
        $this->assertSame([[], __('client.invoices.upgrade_before_renewal'), ['renewed_on']], [$this->payable(), $upgrade->closingReason(), array_keys($upgrade->linkNotices())]);
        $this->assertSame([$this->upgrade(15)->id], $this->payable());
    }

    /** The provider confirms it once the upgrade is closed: staff read it in the history, and the service keeps its product. */
    public function test_staff_check_the_payment_of_an_upgrade_closed_by_a_renewal(): void
    {
        $upgrade = $this->upgrade(15);
        $renewal = $this->renewal();
        SavedPaymentService::recordTaken($upgrade, 'mollie', 'tr_1');
        $this->pay($renewal);

        $this->assertFalse($upgrade->fresh()->fill(['paymethod' => 'mollie', 'external_id' => 'tr_1'])->complete());
        $this->artisan('invoices:delivery')->run();

        $this->assertSame([Invoice::STATUS_CANCELLED, $this->products[10]->id, true], [$upgrade->fresh()->status, $this->service->fresh()->product_id, SavedPaymentService::waitsForStaff($upgrade->fresh())]);
    }

    private function withoutCycle(Invoice $invoice): Invoice
    {
        $invoice->items()->where('type', 'renewal')->update(['data' => '[]']);

        return $invoice->fresh();
    }

    private function sameAs(Product $product): Product
    {
        $same = $this->createProductModel('active', 10, $product->pricing()->first()->only('weekly', 'monthly', 'quarterly', 'annually'));
        PricingService::forgot();

        return $same;
    }

    private function amount(Invoice $invoice, string $type): float
    {
        return round((float) $invoice->items->firstWhere('type', $type)->unit_price_ht, 2);
    }

    private function renewal(string $billing = 'monthly'): Invoice
    {
        return ServiceService::createRenewalInvoice($this->service->fresh(), $billing)->fresh();
    }

    private function upgrade(int $price): Invoice
    {
        return InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $this->products[$price])->fresh();
    }

    private function pay(Invoice $invoice): void
    {
        (float) $invoice->total == 0 ? $invoice->fresh()->complete() : $this->assertTrue($invoice->fresh()->addBalance((float) $invoice->total));
        $this->artisan('invoices:delivery')->run();
    }

    /** @return array<int, int> */
    private function payable(): array
    {
        return Invoice::where('customer_id', $this->customer->id)->orderBy('id')->get()->filter->canPay()->pluck('id')->values()->all();
    }
}
