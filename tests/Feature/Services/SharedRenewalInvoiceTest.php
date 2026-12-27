<?php

namespace Tests\Feature\Services;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\RecordingProductType;
use Tests\Fixtures\RecordingServerType;
use Tests\TestCase;

class SharedRenewalInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $cancelled;

    private Service $kept;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA]);
        $this->customer = $this->createCustomerModel();
        [$this->cancelled, $this->kept] = array_map(function (float $price) {
            $service = $this->createServiceModel($this->customer->id, 'active', ['monthly' => $price]);
            $service->update(['billing' => 'monthly', 'expires_at' => now()->addDays(3)->startOfSecond()]);

            return $service->fresh();
        }, [10, 25]);
    }

    public static function ends(): array
    {
        return [
            'cancelled at once' => [fn (Service $service) => $service->cancel('Reason', new \DateTime, true)],
            'cancelled at the end of the period' => [fn (Service $service) => $service->cancel('Reason', $service->expires_at, false)],
            'expiration' => [fn (Service $service) => $service->expire()],
            'expiration refused by the server and forced' => [function (Service $service) {
                $driver = new RecordingServerType;
                $driver->expireRefusal = 'Account not found';
                app('extension')->addProductType(new RecordingProductType($driver));
                $service->update(['type' => RecordingServerType::UUID]);
                self::assertFalse($service->expire(true)->success);
            }],
            'deletion' => [fn (Service $service) => $service->delete()],
            'deletion, when unpaid invoices are deleted' => [function (Service $service) {
                Setting::updateSettings(['remove_pending_invoice_type' => 'delete']);
                $service->delete();
            }],
            'expiration then deletion' => [fn (Service $service) => ServiceService::terminateAndDelete($service)],
            'end of a planned cancellation' => [fn (Service $service) => $service->markAsCancelled()],
            'renewal removed by the team' => [fn (Service $service, self $test) => $test->performAdminAction('POST', route('admin.services.renew', $service))->assertRedirect()->assertSessionHas('success')],
            'cancellation written on the service' => [fn (Service $service) => $service->update(['status' => Service::STATUS_CANCELLED])],
        ];
    }

    #[DataProvider('ends')]
    public function test_only_the_lines_of_a_service_that_ends_leave_the_invoice(\Closure $end): void
    {
        $invoice = $this->sharedInvoice();
        $this->addOptionLine($invoice, $this->cancelled, 4);
        $kept = $this->addOptionLine($invoice, $this->kept, 6);
        Storage::disk('local')->put($invoice->getPdfPath(), 'with every line');

        $end($this->cancelled->fresh(), $this);

        $stored = $invoice->fresh();
        $this->assertSame(Invoice::STATUS_PENDING, $stored->status);
        $this->assertSame([$this->renewalLine($invoice, $this->kept)->id, $kept->id], $stored->items->pluck('id')->all());
        $this->assertEquals(31, $stored->subtotal);
        $this->assertEquals(round($stored->subtotal + $stored->tax, 2), $stored->total);
        $this->assertNull($stored->items->first()->cancelled_at);
        $this->assertSame([null, $invoice->id], [$this->cancelled->fresh()->invoice_id, $this->kept->fresh()->invoice_id]);
        $this->assertSame([$this->kept->id], ServiceRenewals::where('invoice_id', $invoice->id)->pluck('service_id')->all());
        $this->assertSame(ServiceRenewals::STATUS_CANCELLED, ServiceRenewals::onlyTrashed()->where('service_id', $this->cancelled->id)->sole()->status);
        $this->assertSame(2, InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::REMOVE_LINE)->count());
        Storage::disk('local')->assertMissing($invoice->getPdfPath());
    }

    public function test_a_service_billed_elsewhere_leaves_the_others_on_their_invoice(): void
    {
        $invoice = $this->sharedInvoice();

        $new = InvoiceService::createFreshInvoice($this->customer->id, $invoice->currency, '');
        $new->addService($this->cancelled->fresh());

        $this->assertNotSame($invoice->id, $new->id);
        $this->assertSame([Invoice::STATUS_PENDING, [$this->kept->id]], [$invoice->fresh()->status, $invoice->fresh()->items->pluck('related_id')->all()]);
        $this->assertEquals(25, $invoice->fresh()->subtotal);
        $this->assertSame([$this->cancelled->id], $new->fresh()->items->pluck('related_id')->all());
        $this->assertSame([$new->id, $invoice->id], [$this->cancelled->fresh()->invoice_id, $this->kept->fresh()->invoice_id]);
        $this->assertSame([$new->id], ServiceRenewals::where('service_id', $this->cancelled->id)->pluck('invoice_id')->all());
        $this->assertSame([$invoice->id], ServiceRenewals::where('service_id', $this->kept->id)->pluck('invoice_id')->all());
    }

    public function test_a_paid_invoice_removed_from_a_service_by_the_team_stays_paid(): void
    {
        $invoice = $this->sharedInvoice();
        Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID]);

        $this->performAdminAction('POST', route('admin.services.renew', $this->cancelled))->assertRedirect();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertCount(2, $invoice->fresh()->items->whereNull('cancelled_at'));
        $this->assertSame(2, ServiceRenewals::where('invoice_id', $invoice->id)->count());
        $this->assertNull($this->cancelled->fresh()->invoice_id);
    }

    public function test_a_renewal_whose_payment_is_on_its_way_stays_on_its_invoice(): void
    {
        $invoice = $this->sharedInvoice();
        $invoice->markPaymentInProgress('debit_1');
        $refusal = __('client.invoices.service_being_paid', ['number' => $invoice->identifier()]);

        $this->performAdminAction('POST', route('admin.services.renew', $this->cancelled))->assertSessionHas('error', $refusal);
        $draft = InvoiceService::createFreshInvoice($this->customer->id, $invoice->currency, '');
        $attempt = rescue(fn () => $draft->addService($this->cancelled->fresh()), fn (\Throwable $e) => $e->getMessage(), false);

        $this->assertSame($refusal, $attempt);
        $this->assertSame([Invoice::STATUS_PENDING, 2], [$invoice->fresh()->status, $invoice->fresh()->items->count()]);
        $this->assertSame($invoice->id, $this->cancelled->fresh()->invoice_id);
        $this->assertCount(0, $draft->fresh()->items);
    }

    public function test_paying_what_is_left_renews_the_service_that_is_kept_only(): void
    {
        $invoice = $this->sharedInvoice();
        $this->cancelled->fresh()->cancel('Reason', new \DateTime, true);
        [$cancelledEnd, $keptEnd] = [$this->cancelled->fresh()->expires_at, $this->kept->fresh()->expires_at];

        $invoice->fresh()->complete();

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertEquals($cancelledEnd, $this->cancelled->fresh()->expires_at);
        $this->assertEquals($keptEnd->addMonth(), $this->kept->fresh()->expires_at);
        $this->assertNull(ServiceRenewals::withTrashed()->where('service_id', $this->cancelled->id)->sole()->renewed_at);
        $this->assertSame(0, InvoiceLog::where('invoice_id', $invoice->id)->where('status', InvoiceLog::CANCELLED_SERVICE_RENEWED)->count());
    }

    public function test_the_invoice_is_closed_with_the_last_of_its_services(): void
    {
        $invoice = $this->sharedInvoice();

        $this->cancelled->fresh()->cancel('Reason', new \DateTime, true);
        $this->kept->fresh()->cancel('Reason', new \DateTime, true);

        $stored = $invoice->fresh();
        $this->assertSame(Invoice::STATUS_CANCELLED, $stored->status);
        $this->assertSame([$this->kept->id], $stored->items->pluck('related_id')->all());
        $this->assertSame(0, ServiceRenewals::where('invoice_id', $invoice->id)->count());
    }

    public function test_a_service_whose_invoice_was_shared_is_invoiced_again_once_restored(): void
    {
        $invoice = $this->sharedInvoice();
        $this->cancelled->fresh()->cancel('Reason', $this->cancelled->expires_at, false);
        $this->cancelled->fresh()->uncancel();

        $new = ServiceService::createRenewalInvoice($this->cancelled->fresh(), 'monthly');

        $this->assertNotSame($invoice->id, $new->id);
        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
    }

    public function test_a_draft_and_a_failed_invoice_keep_their_other_lines_too(): void
    {
        $draft = $this->sharedInvoice();
        Invoice::whereKey($draft->id)->update(['status' => Invoice::STATUS_DRAFT]);
        $failed = InvoiceService::createFreshInvoice($this->customer->id, 'USD', '');
        foreach ([$this->cancelled, $this->kept] as $service) {
            InvoiceItem::factory()->create(['invoice_id' => $failed->id, 'type' => 'renewal', 'related_id' => $service->id]);
        }
        Invoice::whereKey($failed->id)->update(['status' => Invoice::STATUS_FAILED]);

        $this->cancelled->fresh()->cancel('Reason', new \DateTime, true);

        $this->assertSame([Invoice::STATUS_DRAFT, Invoice::STATUS_FAILED], [$draft->fresh()->status, $failed->fresh()->status]);
        foreach ([$draft, $failed] as $invoice) {
            $this->assertSame([$this->kept->id], $invoice->fresh()->items->pluck('related_id')->all());
        }
    }

    public function test_a_line_that_is_not_a_renewal_keeps_the_invoice_open(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->cancelled->fresh(), 'monthly');
        $invoice->addCustomProduct(['name' => 'Work', 'description' => 'Work', 'quantity' => 1, 'unit_price_ttc' => 12, 'unit_setup_ttc' => 0]);

        $this->cancelled->fresh()->cancel('Reason', new \DateTime, true);

        $this->assertSame(Invoice::STATUS_PENDING, $invoice->fresh()->status);
        $this->assertSame(['custom_item'], $invoice->fresh()->items->pluck('type')->all());
    }

    public function test_the_upgrade_of_the_cancelled_service_leaves_with_its_renewal(): void
    {
        $alone = ServiceService::createRenewalInvoice($this->cancelled->fresh(), 'monthly');
        $this->addUpgradeLine($alone, $this->cancelled);
        $shared = ServiceService::createRenewalInvoice($this->kept->fresh(), 'monthly');
        $this->addUpgradeLine($shared, $this->kept);
        $other = $this->createServiceModel($this->customer->id);
        InvoiceItem::factory()->create(['invoice_id' => $shared->id, 'type' => 'renewal', 'related_id' => $other->id]);

        $this->cancelled->fresh()->cancel('Reason', new \DateTime, true);
        $other->fresh()->cancel('Reason', new \DateTime, true);

        $this->assertSame(Invoice::STATUS_CANCELLED, $alone->fresh()->status);
        $this->assertSame(Invoice::STATUS_PENDING, $shared->fresh()->status);
        $this->assertSame(['renewal', 'upgrade'], $shared->fresh()->items->pluck('type')->all());
    }

    public function test_an_invoice_attached_to_the_service_without_a_line_of_it_is_closed_as_before(): void
    {
        $invoice = ServiceService::createRenewalInvoice($this->kept->fresh(), 'monthly');
        $this->cancelled->update(['invoice_id' => $invoice->id]);

        $this->cancelled->fresh()->cancel('Reason', new \DateTime, true);

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
    }

    public static function frozenInvoices(): array
    {
        return [
            'issued' => [fn (Invoice $invoice) => $invoice->issue()],
            'numbered for good' => [fn (Invoice $invoice) => $invoice->update(['invoice_number' => Invoice::generateInvoiceNumber(null, false)])],
            'partly paid' => [fn (Invoice $invoice) => $invoice->addBalance(4)],
        ];
    }

    #[DataProvider('frozenInvoices')]
    public function test_an_invoice_whose_amounts_are_settled_is_closed_as_a_whole(\Closure $freeze): void
    {
        $invoice = $this->sharedInvoice();
        Setting::updateSettings(['store_currency' => $invoice->currency]);
        $this->customer->update(['balance' => 50]);
        $freeze($invoice->fresh());

        $this->cancelled->fresh()->cancel('Reason', new \DateTime, true);

        $stored = $invoice->fresh();
        $this->assertSame(Invoice::STATUS_CANCELLED, $stored->status);
        $this->assertCount(2, $stored->items);
        $this->assertEquals(35, $stored->subtotal);
        $this->assertEquals(50, $this->customer->fresh()->balance);
        $this->assertNull($this->kept->fresh()->invoice_id);
    }

    private function sharedInvoice(): Invoice
    {
        $invoice = ServiceService::createRenewalInvoice($this->cancelled->fresh(), 'monthly');
        ServiceService::createRenewalInvoice($this->kept->fresh(), 'monthly', InvoiceService::APPEND_SERVICE, $invoice->id);
        $this->kept->fresh()->update(['invoice_id' => $invoice->id]);
        $this->assertEquals(35, $invoice->fresh()->subtotal);

        return $invoice->fresh();
    }

    private function renewalLine(Invoice $invoice, Service $service): InvoiceItem
    {
        return InvoiceItem::withTrashed()->where(['invoice_id' => $invoice->id, 'type' => 'renewal', 'related_id' => $service->id])->sole();
    }

    private function addOptionLine(Invoice $invoice, Service $service, float $price): InvoiceItem
    {
        return InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id, 'parent_id' => $this->renewalLine($invoice, $service)->id, 'type' => 'config_option_service', 'related_id' => 0,
            'quantity' => 1, 'unit_price_ht' => $price, 'unit_price_ttc' => $price, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ]);
    }

    private function addUpgradeLine(Invoice $invoice, Service $service): void
    {
        $product = $this->createProductModel();
        $upgrade = Upgrade::create(['service_id' => $service->id, 'customer_id' => $this->customer->id, 'old_product_id' => $product->id, 'new_product_id' => $product->id, 'invoice_id' => $invoice->id]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'upgrade', 'related_id' => $upgrade->id]);
    }
}
