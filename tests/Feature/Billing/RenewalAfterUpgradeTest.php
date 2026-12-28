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
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Once an upgrade is paid and delivered, the next period of the service is due at the price of its new product. */
class RenewalAfterUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    /** @var array<int, Product> by monthly price */
    private array $products = [];

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->withoutVite();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'proforma', 'minimum_days_to_force_renewal_with_upgrade' => 3, 'add_setupfee_on_upgrade' => 'false']);
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        foreach ([5, 10, 15] as $price) {
            $this->products[$price] = $this->createProductModel('active', 10, ['monthly' => $price, 'quarterly' => $price * 3]);
        }
        PricingService::forgot();
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->customer->markEmailAsVerified();
        $this->travelTo(Carbon::parse('2026-01-26 00:00:00'));
        $this->service = $this->createServiceModel($this->customer->id, prices: []);
        $this->service->update(['billing' => 'monthly', 'product_id' => $this->products[10]->id, 'expires_at' => Carbon::parse('2026-02-01 00:00:00')]);
    }

    /** Six days left of 31, then a month: 0.97 and 15 for the bigger product, nothing and 5 for the smaller one. */
    #[TestWith(['proforma', 15, 0.97])]
    #[TestWith(['invoice', 15, 0.97])]
    #[TestWith(['proforma', 5, 0.0])]
    #[TestWith(['invoice', 5, 0.0])]
    public function test_the_next_period_is_due_at_the_price_of_the_new_product(string $billingMode, int $price, float $prorata): void
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $before = $this->renewal();
        $upgrade = $this->upgrade($price);
        $this->assertSame([$prorata, [$before->id, $upgrade->id]], [(float) $upgrade->total, $this->payable()]);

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

    public function test_an_upgrade_applied_by_staff_changes_the_next_period_too(): void
    {
        $this->renewal();

        ServiceService::upgradeService($this->service->fresh(), $this->products[15], UpgradeDTO::MODE_NO_INVOICE);

        $this->assertSame([$this->service->fresh()->invoice_id], $this->payable());
        $this->assertEqualsWithDelta(15, (float) $this->service->fresh()->invoice->total, 0.001);
    }

    public function test_the_cycle_asked_for_and_what_was_paid_from_the_balance_are_kept(): void
    {
        $before = $this->renewal('quarterly');
        $this->assertTrue($before->fresh()->addBalance(7));

        $this->pay($this->upgrade(15));

        $after = $this->service->fresh()->invoice;
        $this->assertSame(['quarterly', 45.0], [$after->items->sole()->billing(), (float) $after->total]);
        $this->assertEqualsWithDelta(100 - 0.97, (float) $this->customer->fresh()->balance, 0.001);
    }

    /** Agreed for this service alone, its price does not follow the product. */
    public function test_a_renewal_whose_price_does_not_change_stays_as_it_is(): void
    {
        $this->createPriceModel($this->service->id, 'USD', ['monthly' => 8], 'service');
        PricingService::forgot();
        $renewal = $this->renewal();

        $this->pay($this->upgrade(15));

        $this->assertSame([$renewal->id], $this->payable());
        $this->assertEqualsWithDelta(8, (float) $renewal->fresh()->total, 0.001);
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_an_upgrade_asked_for_before_the_renewal_was_paid_is_asked_for_again(bool $beingPaid): void
    {
        $renewal = $this->renewal();
        $upgrade = $this->upgrade(15);
        if ($beingPaid) {
            InvoiceLog::log($upgrade, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        }

        $this->pay($renewal);

        $this->assertSame($beingPaid ? [$upgrade->id] : [], $this->payable());
        $this->assertSame($beingPaid ? null : __('client.invoices.upgrade_before_renewal'), $upgrade->fresh()->closingReason());
        $this->assertSame($beingPaid ? [] : ['renewed_on'], array_keys($upgrade->fresh()->linkNotices()));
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
