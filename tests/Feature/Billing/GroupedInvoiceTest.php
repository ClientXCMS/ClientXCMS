<?php

namespace Tests\Feature\Billing;

use App\Contracts\Billing\InvoiceItemInterface;
use App\Events\Core\Invoice\InvoiceCancelled;
use App\Events\Core\Invoice\InvoiceCreated;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\CustomItem;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** An invoice bills several services: when one of them is billed elsewhere, the customer owes the same for the others. */
class GroupedInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $small;

    private Product $big;

    private Service $moved;

    private Service $kept;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->withoutVite();
        Setting::updateSettings([
            'store_vat_enabled' => true, 'store_vat_rate' => TaxesService::VAT_RATE_BY_COUNTRY, 'store_mode_tax' => TaxesService::MODE_TAX_EXCLUDED, 'store_currency' => 'USD',
            'minimum_days_to_force_renewal_with_upgrade' => 3, 'add_setupfee_on_upgrade' => 'false',
        ]);
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        [$this->small, $medium, $this->big] = array_map(fn (int $price) => $this->createProductModel('active', 10, ['monthly' => $price, 'quarterly' => $price * 3]), [5, 20, 50]);
        PricingService::forgot();
        $this->customer = Customer::factory()->create(['balance' => 100, 'country' => 'FR']);
        $this->customer->markEmailAsVerified();
        $this->moved = $this->serviceOf($this->small);
        $this->kept = $this->serviceOf($medium);
    }

    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_the_rest_of_the_invoice_is_due_at_the_same_amount(string $billingMode): void
    {
        $grouped = $this->grouped($billingMode);
        $this->assertAmounts($grouped, 39.72, 6.68, 46.40);

        $upgrade = $this->upgrade($this->moved);

        $rest = $this->restOf($grouped, $upgrade);
        $this->assertAmounts($rest, 31.72, 5.08, 36.80);
        $this->assertSame([$this->kept->id], $rest->items->where('type', 'renewal')->pluck('related_id')->all());
        $this->assertSame([$rest->items->firstWhere('type', 'renewal')->id], $rest->items->where('type', 'config_option_service')->pluck('parent_id')->all());
        $this->assertSame(['Agreed'], $rest->items->where('type', 'custom_item')->map(fn ($line) => $line->relatedType()->name)->values()->all());
        $this->assertSame([$rest->id, $upgrade->id], [$this->kept->fresh()->invoice_id, $this->moved->fresh()->invoice_id]);
        $this->assertSame([$this->kept->id], ServiceRenewals::where('invoice_id', $rest->id)->where('status', ServiceRenewals::STATUS_PENDING)->pluck('service_id')->all());
        $this->assertSame([$this->moved->id], ServiceRenewals::where('service_id', $this->moved->id)->pluck('service_id')->all());
    }

    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_each_service_gets_its_period_once_both_invoices_are_paid(string $billingMode): void
    {
        $grouped = $this->grouped($billingMode);
        $upgrade = $this->upgrade($this->moved);
        $rest = $this->restOf($grouped, $upgrade);

        $rest->complete();
        $upgrade->fresh()->complete();
        $this->artisan('invoices:delivery')->run();

        foreach ([$this->moved, $this->kept] as $service) {
            $this->assertEquals($service->expires_at->copy()->addMonth(), $service->fresh()->expires_at);
        }
        $this->assertSame([$this->big->id, $this->kept->product_id], [$this->moved->fresh()->product_id, $this->kept->fresh()->product_id]);
        $this->assertSame([], $this->payable());
    }

    #[TestWith([15])]
    #[TestWith([40])]
    public function test_what_the_customer_paid_from_the_balance_goes_back_once(float $paid): void
    {
        $grouped = $this->grouped('proforma');
        $this->assertTrue($grouped->fresh()->addBalance($paid));

        $upgrade = $this->upgrade($this->moved);

        $this->assertAmounts($this->restOf($grouped, $upgrade), 31.72, 5.08, 36.80);
        $this->assertEqualsWithDelta([0, 100], [(float) $grouped->fresh()->balance, (float) $this->customer->fresh()->balance], 0.001);
    }

    /** A payment that its provider confirms must find the invoice at the amount it was asked for. */
    #[TestWith(['proforma', 'being paid'])]
    #[TestWith(['invoice', 'being paid'])]
    #[TestWith(['proforma', 'settled another way'])]
    #[TestWith(['proforma', 'delivered'])]
    #[TestWith(['invoice', 'delivered'])]
    public function test_an_invoice_that_must_not_change_stays_as_it_is(string $billingMode, string $state): void
    {
        $grouped = $this->grouped($billingMode);
        match ($state) {
            'being paid' => InvoiceLog::log($grouped, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']),
            'settled another way' => $grouped->fresh()->update(['balance' => 2]),
            'delivered' => $grouped->items->where('type', 'renewal')->last()->update(['delivered_at' => now()]),
        };
        $expected = $grouped->fresh()->only('status', 'total', 'balance');

        ServiceService::createRenewalInvoice($this->moved->fresh(), 'quarterly');

        $this->assertSame($expected, $grouped->fresh()->only('status', 'total', 'balance'));
        $this->assertSame(5, $grouped->items()->whereNull('cancelled_at')->count());
        $this->assertSame($grouped->id, $this->kept->fresh()->invoice_id);
    }

    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_a_period_paid_on_another_invoice_is_no_longer_due(string $billingMode): void
    {
        $grouped = $this->grouped($billingMode);
        ServiceRenewals::where('invoice_id', $grouped->id)->where('service_id', $this->moved->id)->delete();
        $paid = InvoiceService::createInvoiceFromService($this->moved->fresh());

        $paid->complete();

        $rest = $this->restOf($grouped);
        $this->assertAmounts($rest, 31.72, 5.08, 36.80);
        $this->assertStringContainsString($paid->fresh()->identifier(), implode($grouped->fresh()->linkNotices()));
    }

    /** The upgrade of another service, billed with the renewal, follows the rest. */
    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_the_upgrade_of_another_service_stays_payable(string $billingMode): void
    {
        $other = Upgrade::create(['service_id' => $this->kept->id, 'old_product_id' => $this->kept->product_id, 'new_product_id' => $this->big->id, 'customer_id' => $this->customer->id]);
        $grouped = $this->grouped($billingMode, function (Invoice $draft) use ($other) {
            $this->line($draft, ['type' => 'upgrade', 'related_id' => $other->id, 'unit_price_ht' => 2]);
            $other->update(['invoice_id' => $draft->id]);
        });

        $upgrade = $this->upgrade($this->moved);

        $rest = $this->restOf($grouped, $upgrade);
        $this->assertSame($rest->id, $other->fresh()->invoice_id);
        $rest->complete();
        $this->artisan('invoices:delivery')->run();
        $this->assertSame($this->big->id, $this->kept->fresh()->product_id);
    }

    /** The other cycle asked for by the customer takes the place of an upgrade that bills more than its service. */
    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_the_renew_button_takes_an_upgrade_off_the_invoice_that_bills_it(string $billingMode): void
    {
        $asked = Upgrade::create(['service_id' => $this->moved->id, 'old_product_id' => $this->small->id, 'new_product_id' => $this->big->id, 'customer_id' => $this->customer->id]);
        $grouped = $this->grouped($billingMode, function (Invoice $draft) use ($asked) {
            $this->line($draft, ['type' => 'upgrade', 'related_id' => $asked->id, 'unit_price_ht' => 2]);
            $asked->update(['invoice_id' => $draft->id]);
        });

        $renewal = ServiceService::createRenewalInvoice($this->moved->fresh(), 'quarterly');

        $rest = $this->restOf($grouped, $renewal);
        $this->assertAmounts($rest, 31.72, 5.08, 36.80);
        $this->assertNotContains('upgrade', $rest->items->pluck('type')->all());
    }

    /** A refused payment closes the lines of the invoice until it is paid. */
    public function test_the_rest_of_an_invoice_whose_payment_was_refused_waits_for_a_payment(): void
    {
        $grouped = $this->grouped('invoice');
        $grouped->fresh()->fail();

        $upgrade = $this->upgrade($this->moved);

        $rest = $this->restOf($grouped, $upgrade);
        $this->assertSame([Invoice::STATUS_PENDING, 0], [$rest->status, $rest->items->whereNotNull('cancelled_at')->count()]);
        $this->assertSame([$this->kept->id], ServiceRenewals::where('invoice_id', $rest->id)->pluck('service_id')->all());
    }

    /** Written before the service was cancelled, the renewal stays refused after it moved to another invoice. */
    public function test_the_lines_of_the_rest_keep_their_date_and_metadata(): void
    {
        $grouped = $this->grouped('invoice');
        $kept = $grouped->items->where('type', 'renewal')->firstWhere('related_id', $this->kept->id);
        $kept->attachMetadata('reference', 'A-12');
        $this->travel(1)->days();

        $upgrade = $this->upgrade($this->moved);

        $line = $this->restOf($grouped, $upgrade)->items->firstWhere('type', 'renewal');
        $this->assertEquals([$kept->created_at, 'A-12'], [$line->created_at, $line->getMetadata('reference')]);
    }

    /** Nothing bills this service any more: the others are renewed as before. */
    #[TestWith(['proforma', 'cancelled'])]
    #[TestWith(['invoice', 'cancelled'])]
    #[TestWith(['proforma', 'expired'])]
    #[TestWith(['invoice', 'expired'])]
    #[TestWith(['proforma', 'deleted'])]
    #[TestWith(['invoice', 'deleted'])]
    #[TestWith(['proforma', 'renewal removed by staff'])]
    #[TestWith(['invoice', 'renewal removed by staff'])]
    public function test_the_rest_of_the_invoice_is_due_once_a_service_ends(string $billingMode, string $end): void
    {
        Setting::updateSettings(['remove_pending_invoice_type' => 'delete']);
        $grouped = $this->grouped($billingMode);
        $service = $this->moved->fresh();

        match ($end) {
            'cancelled' => $service->cancel('No longer needed', now(), true),
            'expired' => $service->expire(true),
            'deleted' => $service->delete(),
            'renewal removed by staff' => $this->performAdminAction('POST', route('admin.services.renew', $service))->assertSessionHas('success'),
        };

        $rest = $this->restOf($grouped);
        $this->assertAmounts($rest, 31.72, 5.08, 36.80);
        $this->assertSame($rest->id, $this->kept->fresh()->invoice_id);
        $this->assertSame([$this->kept->id], ServiceRenewals::where('invoice_id', $rest->id)->where('status', ServiceRenewals::STATUS_PENDING)->pluck('service_id')->all());
        $this->assertNull(Service::withTrashed()->find($service->id)->invoice_id);
    }

    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_the_invoices_name_each_other(string $billingMode): void
    {
        $grouped = $this->grouped($billingMode);

        $upgrade = $this->upgrade($this->moved);

        $rest = $this->restOf($grouped, $upgrade);
        $names = fn (Invoice ...$invoices) => implode(', ', array_map(fn (Invoice $invoice) => __('client.invoices.links.invoice', ['number' => $invoice->identifier()]), $invoices));
        $this->assertSame(['replaced_by' => __('client.invoices.links.replaced_by', ['invoices' => $names($rest, $upgrade)])], $grouped->fresh()->linkNotices());
        foreach ([$rest, $upgrade] as $invoice) {
            $this->assertSame(['replaces' => __('client.invoices.links.replaces', ['invoices' => $names($grouped)])], $invoice->fresh()->linkNotices());
        }
        $this->actingAs($this->customer)->get(route('front.invoices.show', $grouped))->assertOk()->assertSee($upgrade->identifier());
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
    }

    /** An issued invoice takes no line any more: the renewal asked for is not recorded, and the first invoice stays due. */
    /** An extension waives what it billed as the invoice closes, like a late fee: it is not asked for again. */
    #[TestWith(['waived with it', 36.80])]
    #[TestWith(['still due', 42.80])]
    #[TestWith(['extension removed', 42.80])]
    public function test_the_rest_of_the_invoice_leaves_out_a_line_waived_with_it(string $fee, float $total): void
    {
        $fee === 'extension removed' || $this->extensionThatBills($fee === 'waived with it');
        $grouped = $this->grouped('proforma', fn (Invoice $draft) => $this->line($draft, ['type' => 'fee', 'related_id' => 0, 'unit_price_ht' => 5]));

        $rest = $this->restOf($grouped, $this->upgrade($this->moved));

        $this->assertSame($fee === 'waived with it' ? 0 : 1, $rest->items->where('type', 'fee')->count());
        $this->assertEqualsWithDelta($total, (float) $rest->total, 0.001);
    }

    public function test_an_invoice_whose_other_lines_are_waived_leaves_nothing_due(): void
    {
        $this->extensionThatBills(true);
        $renewal = ServiceService::createRenewalInvoice($this->moved, 'monthly');
        $this->line($renewal, ['type' => 'fee', 'related_id' => 0, 'unit_price_ht' => 5]);

        $upgrade = $this->upgrade($this->moved);

        $this->assertSame([[$upgrade->id], ['replaced_by']], [$this->payable(), array_keys($renewal->fresh()->linkNotices())]);
    }

    public function test_a_change_that_is_not_recorded_announces_no_invoice(): void
    {
        $grouped = $this->grouped('invoice');
        $issued = $this->issuedInvoice();
        $announced = $this->announced();

        try {
            ServiceService::createRenewalInvoice($this->moved->fresh(), 'quarterly', InvoiceService::APPEND_SERVICE, $issued->id);
            $this->fail('The renewal was added to an issued invoice.');
        } catch (\LogicException) {
        }

        $this->assertSame([], (array) $announced);
        $this->assertSame([$grouped->id, $issued->id], $this->payable());
    }

    /** Two services taken off the invoice at once: only what is still due in the end is announced. */
    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_the_rest_of_the_invoice_is_announced_once(string $billingMode): void
    {
        $third = $this->serviceOf($this->small);
        $grouped = $this->grouped($billingMode, fn (Invoice $draft) => $draft->addService($third->fresh()));
        $announced = $this->announced();

        $upgrades = DB::transaction(fn () => array_map($this->upgrade(...), [$this->moved, $third]));

        $rest = $this->restOf($grouped, ...$upgrades);
        $this->assertSame([$this->kept->id], $rest->items->where('type', 'renewal')->pluck('related_id')->values()->all());
        $this->assertSame([$upgrades[0]->id, $upgrades[1]->id, $rest->id], (array) $announced);
        $this->assertSame($billingMode === 'invoice', $rest->isElectronicallyLocked());
    }

    private function extensionThatBills(bool $waivesOnceClosed): void
    {
        $fee = new class
        {
            public bool $waived = false;

            public function isWaived(): bool
            {
                return $this->waived;
            }
        };
        app('extension')->addInvoiceItem(new class($fee) implements InvoiceItemInterface
        {
            public function __construct(private object $fee) {}

            public function uuid(): string
            {
                return 'fee';
            }

            public function type(): string
            {
                return 'fee';
            }

            public function relatedType(InvoiceItem $item): object
            {
                return $this->fee;
            }

            public function tryDeliver(InvoiceItem $item): bool
            {
                return true;
            }
        });
        $waivesOnceClosed && Event::listen(InvoiceCancelled::class, fn () => $fee->waived = true);
    }

    /** @return \ArrayObject<int, int> the invoices announced from now on */
    private function announced(): \ArrayObject
    {
        $announced = new \ArrayObject;
        Event::listen(InvoiceCreated::class, fn (InvoiceCreated $event) => $announced->append($event->invoice->id));

        return $announced;
    }

    private function issuedInvoice(): Invoice
    {
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');
        $this->line($draft, ['type' => 'custom_item', 'related_id' => CustomItem::create(['name' => 'Agreed', 'description' => ''])->id, 'unit_price_ht' => 5]);
        InvoiceService::validateDraft($draft->fresh());

        return $draft->fresh();
    }

    private function serviceOf(Product $product): Service
    {
        $service = $this->createServiceModel($this->customer->id, prices: []);
        $service->update(['billing' => 'monthly', 'product_id' => $product->id, 'expires_at' => now()->addDays(2)->startOfMinute()]);

        return $service->fresh();
    }

    /** Two services with an option each, and a line at another rate with its own discount: 8 and 23 at 20 percent, 8.72 at 5.5 percent. */
    private function grouped(string $billingMode, ?\Closure $more = null): Invoice
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');
        foreach ([$this->moved, $this->kept] as $service) {
            $draft->addService($service->fresh());
            $this->line($draft, ['type' => 'config_option_service', 'related_id' => 0, 'unit_price_ht' => 3, 'parent_id' => $draft->items()->where('type', 'renewal')->latest('id')->value('id')]);
        }
        $this->line($draft, ['type' => 'custom_item', 'related_id' => CustomItem::create(['name' => 'Agreed', 'description' => ''])->id, 'quantity' => 3, 'unit_price_ht' => 2.35, 'unit_setup_ht' => 1, 'vat_rate' => 5.5,
            'discount' => ['code' => 'AGREED', 'type' => 'fixed', 'value_price' => 1.33, 'value_setup' => 0, 'sub_price' => '1.33', 'sub_setup' => '0.00']]);
        $more && $more($draft);
        $draft->fresh()->recalculate();
        InvoiceService::validateDraft($draft->fresh());
        $this->assertSame($billingMode === 'invoice', $draft->fresh()->isElectronicallyLocked());

        return $draft->fresh();
    }

    private function line(Invoice $invoice, array $attributes): InvoiceItem
    {
        return $invoice->items()->create($attributes + ['name' => 'Line', 'description' => '', 'quantity' => 1, 'unit_price_ttc' => 0, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0, 'vat_rate' => 20, 'data' => []]);
    }

    private function upgrade(Service $service): Invoice
    {
        return InvoiceService::createInvoiceFromUpgrade($service->fresh(), $this->big)->fresh();
    }

    private function restOf(Invoice $grouped, Invoice ...$others): Invoice
    {
        $rest = Invoice::findOrFail(array_values(array_diff($this->payable(), array_map(fn (Invoice $invoice) => $invoice->id, $others)))[0]);
        $this->assertCount(1 + count($others), $this->payable());
        $this->assertSame(Invoice::STATUS_CANCELLED, $grouped->fresh()->status);

        return $rest;
    }

    private function assertAmounts(Invoice $invoice, float $subtotal, float $tax, float $total): void
    {
        $this->assertEqualsWithDelta([$subtotal, $tax, $total], array_map('floatval', [$invoice->subtotal, $invoice->tax, $invoice->total]), 0.001);
    }

    /** @return array<int, int> */
    private function payable(): array
    {
        return Invoice::where('customer_id', $this->customer->id)->orderBy('id')->get()->filter->canPay()->pluck('id')->values()->all();
    }
}
