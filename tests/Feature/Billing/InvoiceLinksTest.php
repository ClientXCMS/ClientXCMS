<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** From an invoice to the one that takes its place, and back: the customer and staff follow the number and the link. */
class InvoiceLinksTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $big;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->withoutVite();
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'minimum_days_to_force_renewal_with_upgrade' => 3, 'add_setupfee_on_upgrade' => 'false']);
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        [$small, $this->big] = array_map(fn (int $price) => $this->createProductModel('active', 10, ['monthly' => $price]), [5, 50]);
        PricingService::forgot();
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->customer->markEmailAsVerified();
        $this->service = $this->createServiceModel($this->customer->id, prices: []);
        $this->service->update(['billing' => 'monthly', 'product_id' => $small->id, 'expires_at' => now()->addDays(2)->startOfMinute()]);
    }

    #[TestWith(['proforma', false])]
    #[TestWith(['invoice', false])]
    #[TestWith(['invoice', true])]
    public function test_a_replaced_invoice_and_the_one_that_replaces_it_name_each_other(string $billingMode, bool $renewed): void
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        [$old, $new] = $renewed ? [$this->upgrade(), $this->renewal()] : [$this->renewal(), $this->upgrade()];

        $this->assertLinked($old, 'replaced_by', $new);
        $this->assertLinked($new, 'replaces', $old);
        $this->assertStringContainsString($this->notice('replaces', $old), $new->fresh()->fiscalPartiesForPdf()['buyer']['additional_details']);
        $this->assertStringNotContainsString($new->identifier(), (string) $old->fresh()->fiscalPartiesForPdf()['buyer']['additional_details']);
    }

    public function test_an_invoice_closed_as_its_period_is_paid_names_the_one_that_was_paid(): void
    {
        $renewal = $this->renewal();
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $upgrade = $this->upgrade();

        $upgrade->fresh()->complete();

        $this->assertLinked($renewal, 'period_paid_on', $upgrade->fresh());
        $this->assertLinked($upgrade->fresh(), 'replaces', $renewal);
    }

    /** Read by extensions: closed as its period was paid on another one, and for no other reason. */
    public function test_an_invoice_tells_whether_its_period_was_paid_elsewhere(): void
    {
        $renewal = $this->renewal();
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $upgrade = $this->upgrade();
        $upgrade->fresh()->complete();
        $replaced = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_CANCELLED]);
        $replaced->markReplacedBy($upgrade);
        $open = Invoice::factory()->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_PENDING]);
        $open->attachMetadata(Invoice::PERIOD_PAID_ON, $upgrade->id);

        $this->assertSame([true, false, false], array_map(fn (Invoice $invoice) => $invoice->fresh()->isClosedForPeriodPaidElsewhere(), [$renewal, $replaced, $open]));
    }

    /** What an issued invoice prints is final. */
    public function test_a_link_added_after_the_issue_is_shown_but_not_printed(): void
    {
        Setting::updateSettings(['billing_mode' => 'invoice']);
        $renewal = $this->renewal();
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $upgrade = $this->upgrade();

        ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');

        $this->assertLinked($renewal, 'replaces', $upgrade);
        $this->assertStringNotContainsString($upgrade->identifier(), (string) $renewal->fresh()->fiscalPartiesForPdf()['buyer']['additional_details']);
    }

    public function test_an_invoice_that_replaces_several_names_them_once_each(): void
    {
        $new = $this->renewal();
        [$first, $second] = Invoice::factory()->count(2)->create(['customer_id' => $this->customer->id, 'status' => Invoice::STATUS_CANCELLED])->all();

        foreach ([$second, $first, $second->fresh()] as $old) {
            $old->markReplacedBy(Invoice::find($new->id));
        }

        $this->assertSame(['replaces' => __('client.invoices.links.replaces', ['invoices' => collect([$second, $first])->map(fn ($old) => __('client.invoices.links.invoice', ['number' => $old->identifier()]))->implode(', ')])], $new->fresh()->linkNotices());
        $this->assertSame(1, InvoiceLog::where('invoice_id', $second->id)->where('status', 'replaced_by')->count());
    }

    /** A service can change hands, a draft is not sent yet. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_an_invoice_that_its_customer_cannot_open_is_not_named(bool $draft): void
    {
        $old = $this->renewal();
        $new = Invoice::factory()->create(['customer_id' => $draft ? $this->customer->id : $this->createCustomerModel()->id, 'status' => $draft ? Invoice::STATUS_DRAFT : Invoice::STATUS_PENDING]);

        $old->markReplacedBy($new);

        $this->assertSame([], $old->fresh()->linkNotices('front.invoices.show'));
    }

    private function renewal(): Invoice
    {
        return ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly');
    }

    private function upgrade(): Invoice
    {
        InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $this->big);

        return Upgrade::where('service_id', $this->service->id)->latest('id')->firstOrFail()->invoice;
    }

    private function notice(string $link, Invoice $other, ?string $route = null): string
    {
        $name = __('client.invoices.links.invoice', ['number' => $other->identifier()]);

        return __('client.invoices.links.'.$link, ['invoices' => $route === null ? $name : '<a href="'.route($route, $other, false).'" class="underline">'.$name.'</a>']);
    }

    private function assertLinked(Invoice $invoice, string $link, Invoice $other): void
    {
        $this->actingAs($this->customer, 'web')->get(route('front.invoices.show', $invoice))->assertOk()
            ->assertSee($this->notice($link, $other, 'front.invoices.show'), false);
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        $this->performAdminAction('GET', route('admin.invoices.show', $invoice))->assertOk()
            ->assertSee($this->notice($link, $other, 'admin.invoices.show'), false)
            ->assertSee(__('admin.invoices.show.logs.statuses.'.$link));
        $this->assertSame([['invoice' => $other->identifier()]], InvoiceLog::where('invoice_id', $invoice->id)->where('status', $link)->get()->pluck('context')->all());
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }
}
