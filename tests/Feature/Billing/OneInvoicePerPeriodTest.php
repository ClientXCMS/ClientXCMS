<?php

namespace Tests\Feature\Billing;

use App\DTO\Store\UpgradeDTO;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Subscription;
use App\Models\Billing\Upgrade;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Store\Product;
use App\Services\Billing\InvoiceService;
use App\Services\Billing\SavedPaymentService;
use App\Services\Core\PaymentTypeService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use App\Services\Store\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\RecordingSourcesGatewayType;
use Tests\TestCase;

/** A customer has one invoice to pay for the next period of a service, and one for its next product: the last one asked for. */
class OneInvoicePerPeriodTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Product $small;

    private Product $medium;

    private Product $big;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->withoutVite();
        Setting::updateSettings([
            'store_vat_enabled' => false,
            'store_currency' => 'USD',
            'billing_mode' => 'proforma',
            'minimum_days_to_force_renewal_with_upgrade' => 3,
            'add_setupfee_on_upgrade' => 'false',
        ]);
        Gateway::updateOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        [$this->small, $this->medium, $this->big] = array_map(fn (int $price) => $this->createProductModel('active', 10, ['monthly' => $price, 'quarterly' => $price * 3]), [5, 20, 50]);
        PricingService::forgot();
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->customer->markEmailAsVerified();
        $this->service = $this->serviceOf($this->small);
    }

    #[TestWith(['proforma'])]
    #[TestWith(['invoice'])]
    public function test_an_upgrade_takes_the_place_of_the_renewal_it_bills_too(string $billingMode): void
    {
        Setting::updateSettings(['billing_mode' => $billingMode]);
        $renewal = $this->renewal();

        $upgrade = $this->upgrade($this->big);

        $this->assertSame([$upgrade->id], $this->payable());
        $this->assertSame($upgrade->id, $this->service->fresh()->invoice_id);
        $this->assertSame(1, InvoiceLog::where('invoice_id', $renewal->id)->where('status', InvoiceLog::CANCEL_INVOICE)->count());
        $this->assertCustomerReads($renewal, 'client.invoices.replaced_by_upgrade');
        $this->assertSame([], ServiceRenewals::where('invoice_id', $renewal->id)->pluck('id')->all());
    }

    /** The customer who gives up the upgrade renews from the page of the service, even once it is suspended for its expiry. */
    #[TestWith([0, Service::STATUS_ACTIVE])]
    #[TestWith([4, Service::STATUS_SUSPENDED])]
    public function test_the_renew_button_gives_the_renewal_back(int $daysLater, string $status): void
    {
        $this->renewal();
        $upgrade = $this->upgrade($this->big);
        $this->travel($daysLater)->days();
        $this->artisan('services:expire')->run();
        $this->assertSame($status, $this->service->fresh()->status);
        $expiresAt = $this->service->fresh()->expires_at;

        $this->renew();

        $renewal = $this->service->fresh()->invoice;
        $this->assertSame([$renewal->id], $this->payable());
        $this->assertSame(['renewal'], $renewal->items->pluck('type')->all());
        $this->assertEqualsWithDelta(5, (float) $renewal->total, 0.001);
        $this->assertCustomerReads($upgrade, 'client.invoices.replaced');

        $renewal->complete();
        $this->assertEquals($expiresAt->copy()->addMonth(), $this->service->fresh()->expires_at);
        $this->assertSame([Service::STATUS_ACTIVE, $this->small->id], [$this->service->fresh()->status, $this->service->fresh()->product_id]);
    }

    /** Whatever closes the unpaid upgrade, the next run of the scheduled task invoices the renewal before the service ends. */
    #[TestWith(['cancel'])]
    #[TestWith(['delete'])]
    public function test_the_scheduled_task_gives_the_renewal_back_once_the_upgrade_is_closed(string $closing): void
    {
        $this->renewal();
        $this->upgrade($this->big);

        Setting::updateSettings(['remove_pending_invoice' => 1, 'remove_pending_invoice_type' => $closing]);
        $this->travel(25)->hours();
        $this->artisan('clientxcms:invoice-delete')->run();
        $this->assertSame([], $this->payable());
        $this->artisan('services:renewals')->run();

        $renewal = $this->service->fresh()->invoice;
        $this->assertSame([$renewal->id], $this->payable());
        $this->assertSame(['renewal'], $renewal->items->pluck('type')->all());
        $this->assertEqualsWithDelta(5, (float) $renewal->total, 0.001);
        $this->assertTrue($this->service->fresh()->expires_at->isFuture());
    }

    public function test_the_automatic_payment_still_takes_the_renewal_alone(): void
    {
        $this->renewal();
        $upgrade = $this->upgrade($this->big);

        $debits = $this->automaticPayment();

        $this->assertSame([5.0], array_values($debits));
        $this->assertSame([array_key_first($debits)], $this->payable());
        $this->assertCustomerReads($upgrade, 'client.invoices.replaced');
    }

    public function test_what_the_customer_paid_on_the_replaced_renewal_goes_back_once(): void
    {
        $renewal = $this->renewal();
        $this->assertTrue($renewal->fresh()->addBalance(2));
        $this->assertEqualsWithDelta(98, (float) $this->customer->fresh()->balance, 0.001);

        $this->upgrade($this->big);
        $this->upgrade($this->medium);

        $this->assertEqualsWithDelta(100, (float) $this->customer->fresh()->balance, 0.001);
        $this->assertSame([Invoice::STATUS_CANCELLED, 0.0, 5.0], [$renewal->fresh()->status, (float) $renewal->fresh()->balance, (float) $renewal->fresh()->total]);
    }

    /** Staff note there a payment made elsewhere, a quote the discount that was agreed. */
    public function test_a_renewal_partly_settled_another_way_stays_as_it_is(): void
    {
        $renewal = $this->renewal();
        $renewal->update(['balance' => 2]);
        $total = (float) $renewal->fresh()->total;

        $upgrade = $this->upgrade($this->big);

        $this->assertSame([$renewal->id, $upgrade->id], $this->payable());
        $this->assertEqualsWithDelta($total, (float) $renewal->fresh()->total, 0.001);
        $this->assertSame(0, $renewal->items()->whereNotNull('cancelled_at')->count());
        $this->assertSame($renewal->id, $this->service->fresh()->invoice_id);
    }

    /** A reseller gets a period before paying it. */
    public function test_a_period_already_delivered_stays_due(): void
    {
        $renewal = $this->renewal();
        $renewal->items()->update(['delivered_at' => now()]);

        $upgrade = $this->upgrade($this->big);

        $this->assertSame([$renewal->id, $upgrade->id], $this->payable());
    }

    /** Once an invoice is closed, a payment that its provider confirms later would only be announced to staff. */
    #[TestWith(['provider page'])]
    #[TestWith(['saved method'])]
    #[TestWith(['checked by staff'])]
    public function test_a_renewal_being_paid_stays_open_and_settles_the_period(string $payment): void
    {
        $renewal = $this->renewal();
        InvoiceLog::log($renewal, match ($payment) {
            'provider page' => InvoiceLog::PAY_INVOICE,
            'saved method' => InvoiceLog::PENDING_INVOICE,
            'checked by staff' => InvoiceLog::PAYMENT_MISMATCH,
        }, ['gateway' => 'stripe', 'external_id' => 'pi_1']);

        $upgrade = $this->upgrade($this->big);
        $this->assertSame([$renewal->id, $upgrade->id], $this->payable());
        $renewal->fresh()->complete();

        $this->assertSame(Invoice::STATUS_PAID, $renewal->fresh()->status);
        $this->assertSame([], $this->payable());
    }

    public function test_the_renew_button_gives_back_the_renewal_being_paid(): void
    {
        $renewal = $this->renewal();
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $upgrade = $this->upgrade($this->big);

        $this->renew();

        $this->assertSame([$renewal->id], $this->payable());
        $this->assertCustomerReads($upgrade, 'client.invoices.replaced');
    }

    /** The same rule for the upgrade: whichever is paid first settles the period. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_renewing_leaves_an_upgrade_being_paid_open(bool $upgradePaid): void
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $upgrade = $this->upgrade($this->big);
        InvoiceLog::log($upgrade, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);

        $this->renew();

        $renewal = $this->service->fresh()->invoice;
        $this->assertSame([$upgrade->id, $renewal->id], $this->payable());
        $this->assertSame(['renewal'], $renewal->items->pluck('type')->all());
        [$paid, $other] = $upgradePaid ? [$upgrade, $renewal] : [$renewal, $upgrade];
        $paid->fresh()->complete();
        $this->assertSame([], $this->payable());
        $this->assertSame(['period_paid_on'], array_keys($other->fresh()->linkNotices()));
    }

    /** A payment page left open must not stop the automatic payment, which never buys the upgrade. */
    public function test_the_automatic_payment_takes_the_renewal_alone_while_an_upgrade_is_being_paid(): void
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $upgrade = $this->upgrade($this->big);
        InvoiceLog::log($upgrade, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $this->artisan('services:renewals')->run();
        $this->assertSame($upgrade->id, $this->service->fresh()->invoice_id);

        $debits = $this->automaticPayment();

        $this->assertSame([5.0], array_values($debits));
        $this->assertNotSame($upgrade->id, array_key_first($debits));
    }

    /** What an issued invoice prints is final: the link to the one it replaces stays on the page. */
    public function test_the_invoice_of_the_automatic_payment_links_to_the_one_it_replaces(): void
    {
        Setting::updateSettings(['billing_mode' => 'invoice']);
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $upgrade = $this->upgrade($this->big);
        $this->artisan('services:renewals')->run();
        $this->assertSame($upgrade->id, $this->service->fresh()->invoice_id);

        $renewal = Invoice::findOrFail(array_key_first($this->automaticPayment()));

        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
        $this->assertSame(['replaces'], array_keys($renewal->linkNotices()));
        $this->assertStringNotContainsString($upgrade->identifier(), (string) $renewal->fiscalPartiesForPdf()['buyer']['additional_details']);
    }

    /** The price of the next upgrade starts from the product the paid one gives. */
    #[TestWith(['customer'])]
    #[TestWith([UpgradeDTO::MODE_INVOICE])]
    #[TestWith([UpgradeDTO::MODE_NO_INVOICE])]
    public function test_another_upgrade_is_asked_for_once_the_paid_one_is_delivered(string $asked): void
    {
        $this->service->update(['expires_at' => now()->addDays(20)->startOfMinute()]);
        $this->upgrade($this->medium)->complete();
        $ask = fn () => $asked === 'customer'
            ? $this->actingAs($this->customer, 'web')->get(route('front.services.upgrade_process', ['service' => $this->service->uuid, 'product' => $this->big->id]))
            : $this->performAdminAction('POST', route('admin.services.upgrade', ['service' => $this->service->id]), ['product_id' => $this->big->id, 'type' => $asked]);

        $ask()->assertSessionHas('error', __('client.alerts.service_upgrade_awaited'));
        $this->assertSame([[], $this->small->id, 1], [$this->payable(), $this->service->fresh()->product_id, Upgrade::count()]);

        $this->artisan('invoices:delivery')->run();
        $this->flushSession();
        $ask()->assertSessionMissing('error');
        $this->assertSame([$this->big->id, 2], [Upgrade::latest('id')->first()->new_product_id, Upgrade::count()]);
    }

    #[TestWith(['stripe', 'refused'])]
    #[TestWith(['stripe', 'left'])]
    #[TestWith(['balance'])]
    #[TestWith(['none'])]
    public function test_a_renewal_whose_payment_is_over_is_replaced(string $gateway, ?string $end = null): void
    {
        $renewal = $this->renewal();
        Gateway::updateOrCreate(['uuid' => $gateway], ['name' => $gateway, 'status' => 'active', 'minimal_amount' => 0]);
        $renewal->update(['paymethod' => $gateway]);
        InvoiceLog::log($renewal, InvoiceLog::PAY_INVOICE, ['gateway' => $gateway]);
        match ($end) {
            'refused' => $renewal->fresh()->fail(),
            'left' => $renewal->fresh()->recordPaymentLeft($gateway),
            null => null,
        };

        $upgrade = $this->upgrade($this->big);

        $this->assertSame([$upgrade->id], $this->payable());
    }

    /** Neither the customer nor the scheduled task would get this renewal back. */
    public function test_a_renewal_that_the_customer_cannot_ask_for_again_stays_open(): void
    {
        $renewal = $this->renewal();
        $this->service->fresh()->update(['max_renewals' => 1, 'renewals' => 1]);

        $upgrade = $this->upgrade($this->big);

        $this->assertSame([$renewal->id, $upgrade->id], $this->payable());
        $this->assertSame($renewal->id, $this->service->fresh()->invoice_id);
    }

    /** The price of an upgrade starts from the product of the service: only the last one asked for is payable. */
    #[TestWith([2])]
    #[TestWith([20])]
    public function test_an_upgrade_takes_the_place_of_the_previous_one(int $daysLeft): void
    {
        $this->service->update(['expires_at' => now()->addDays($daysLeft)->startOfMinute()]);
        $first = $this->upgrade($this->medium);

        $second = $this->upgrade($this->big);

        $this->assertSame([$second->id], $this->payable());
        $this->assertCustomerReads($first, 'client.invoices.replaced');
    }

    public function test_the_upgrade_of_another_service_stays_open(): void
    {
        $service = $this->service;
        $this->service = $this->serviceOf($this->small);
        $other = $this->upgrade($this->medium);
        $this->service = $service;

        $upgrade = $this->upgrade($this->big);

        $this->assertSame([$other->id, $upgrade->id], $this->payable());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([false, 'taken'])]
    #[TestWith([false, 'without an answer'])]
    public function test_an_upgrade_paid_while_another_one_waits_closes_it(bool $firstPaid, string $firstPayment = 'none'): void
    {
        $this->service->update(['expires_at' => now()->addDays(20)->startOfMinute()]);
        $first = $this->upgrade($this->medium);
        InvoiceLog::log($first, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
        $second = $this->upgrade($this->big);
        $this->assertSame([$first->id, $second->id], $this->payable());
        [$paid, $other] = $firstPaid ? [$first, $second] : [$second, $first];
        match ($firstPayment) {
            'taken' => SavedPaymentService::recordTaken($first, 'stripe', 'pi_1'),
            'without an answer' => $first->attachMetadata('saved_payment_attempt_stripe', now()->getTimestampMs()),
            'none' => null,
        };

        $paid->fresh()->complete();

        $this->assertSame([], $this->payable());
        $this->assertCustomerReads($other, 'client.invoices.upgrade_outdated');
        $this->artisan('invoices:delivery')->run();
        $this->assertSame($firstPaid ? $this->medium->id : $this->big->id, $this->service->fresh()->product_id);
    }

    public function test_an_upgrade_applied_by_staff_closes_the_one_that_waits(): void
    {
        $this->service->update(['expires_at' => now()->addDays(20)->startOfMinute()]);
        $upgrade = $this->upgrade($this->medium);

        ServiceService::upgradeService($this->service->fresh(), $this->big, UpgradeDTO::MODE_NO_INVOICE);

        $this->assertSame([], $this->payable());
        $this->assertCustomerReads($upgrade, 'client.invoices.upgrade_outdated');
    }

    /** A reseller gets an upgrade before paying it. */
    public function test_an_upgrade_already_delivered_stays_due(): void
    {
        $this->service->update(['expires_at' => now()->addDays(20)->startOfMinute()]);
        $delivered = $this->upgrade($this->medium);
        $delivered->items()->sole()->tryDeliver();
        $this->assertSame([$delivered->id], $this->payable());

        $next = $this->upgrade($this->big);
        $this->assertSame([$delivered->id, $next->id], $this->payable());
        $next->fresh()->complete();

        $this->assertSame([$delivered->id], $this->payable());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_renewal_asked_for_after_a_refused_payment_replaces_the_first(bool $automatic): void
    {
        $refused = $this->renewal();
        $refused->fresh()->fail();

        $automatic ? $this->automaticPayment() : $this->renew();

        $renewal = $this->service->fresh()->invoice;
        $this->assertNotSame($refused->id, $renewal->id);
        $this->assertSame([$renewal->id], $this->payable());
        $this->assertCustomerReads($refused, 'client.invoices.replaced');
    }

    /** Refused once, then being paid again, it stays open until the other invoice settles what it bills. */
    #[TestWith(['renewal'])]
    #[TestWith(['upgrade'])]
    public function test_an_invoice_refused_once_is_no_longer_due_when_another_one_is_paid(string $bills): void
    {
        $refused = $bills === 'renewal' ? $this->renewal() : $this->upgrade($this->medium);
        $refused->fresh()->fail();
        InvoiceLog::log($refused, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);

        $paid = $this->upgrade($this->big);
        $this->assertSame([[$refused->id, $paid->id], Invoice::STATUS_FAILED], [$this->payable(), $refused->fresh()->status]);
        $paid->complete();
        $this->artisan('invoices:delivery')->run();

        $this->assertSame([[], Invoice::STATUS_CANCELLED], [$this->payable(), $refused->fresh()->status]);
    }

    /** The invoice is read, then its payment is confirmed by another request, then it is about to be closed. */
    #[TestWith(['renew button'])]
    #[TestWith(['automatic payment'])]
    #[TestWith(['another cycle'])]
    public function test_an_invoice_paid_while_its_renewal_is_asked_for_stays_paid(string $asked): void
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $invoice = $asked === 'another cycle' ? $this->renewal() : $this->upgrade($this->big);
        $this->service->fresh()->update(['invoice_id' => $invoice->id]);
        $read = $asked === 'another cycle' ? 'select * from `invoices` where `invoices`.`id` = ?' : 'from `invoices` where `id` in (select `invoice_id` from `upgrades`';
        $armed = true;
        DB::listen(function ($query) use ($invoice, $read, &$armed) {
            if ($armed && str_contains($query->sql, $read) && ! str_ends_with($query->sql, 'for update')) {
                $armed = false;
                Invoice::findOrFail($invoice->id)->complete();
            }
        });

        $debits = match ($asked) {
            'renew button' => $this->renew(),
            'automatic payment' => $this->automaticPayment(),
            'another cycle' => ServiceService::createRenewalInvoice($this->service->fresh(), 'quarterly'),
        };
        $this->assertFalse($armed);

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(0, $invoice->items()->whereNotNull('cancelled_at')->count());
        if ($asked === 'automatic payment') {
            $this->assertSame([[], []], [$debits, $this->payable()]);
        }
        $this->artisan('invoices:delivery')->run();
        $this->assertSame($asked === 'another cycle' ? $this->small->id : $this->big->id, $this->service->fresh()->product_id);
    }

    /** The stored row, once locked, tells whether an invoice can still be closed. */
    public function test_a_replaced_invoice_is_read_under_its_lock(): void
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->upgrade($this->big);
        $reads = [];
        DB::listen(function ($query) use (&$reads) {
            if (preg_match('/^select \* from `(services|invoices)` where `\1`\.`id` = \?/', $query->sql, $table)) {
                $reads[$table[1]] ??= str_ends_with($query->sql, 'for update');
            }
        });

        $this->assertCount(1, ServiceService::cancelUpgradesWithRenewal($this->service));

        $this->assertSame(['services' => true, 'invoices' => true], $reads);
    }

    public function test_a_renewal_for_another_cycle_tells_why_the_first_is_closed(): void
    {
        $monthly = $this->renewal();

        $quarterly = ServiceService::createRenewalInvoice($this->service->fresh(), 'quarterly');

        $this->assertSame([$quarterly->id], $this->payable());
        $this->assertCustomerReads($monthly, 'client.invoices.replaced');
    }

    public function test_a_renewal_for_another_cycle_leaves_the_other_services_of_the_invoice_due(): void
    {
        $grouped = $this->renewal();
        $other = $this->serviceOf($this->small);
        $grouped->addService($other);

        $quarterly = ServiceService::createRenewalInvoice($this->service->fresh(), 'quarterly');

        $rest = $other->fresh()->invoice;
        $this->assertEqualsCanonicalizing([$rest->id, $quarterly->id], $this->payable());
        $this->assertSame([$other->id], $rest->items->pluck('related_id')->all());
        $this->assertSame($quarterly->id, $this->service->fresh()->invoice_id);
    }

    /** A draft is not payable: it takes the place of the upgrade when staff validate it. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_draft_takes_the_place_of_the_upgrade_once_validated(bool $api): void
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $upgrade = $this->upgrade($this->big);
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'staff');
        $draft->addService($this->service->fresh());
        $this->assertSame([$upgrade->id], $this->payable());
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $api
            ? $this->performAction('POST', '/api/application/invoices/'.$draft->id.'/validate')->assertOk()
            : $this->performAdminAction('POST', route('admin.invoices.validate', $draft))->assertSessionHas('success');

        $this->assertSame([$draft->id], $this->payable());
        $this->assertSame($draft->id, $this->service->fresh()->invoice_id);
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_renewal_added_by_staff_to_a_payable_invoice_takes_the_place_of_the_upgrade(bool $fromService): void
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $upgrade = $this->upgrade($this->big);
        $invoice = Invoice::factory()->create(['customer_id' => $this->customer->id, 'currency' => 'USD', 'status' => Invoice::STATUS_PENDING, 'total' => 0]);

        $fromService
            ? ServiceService::createRenewalInvoice($this->service->fresh(), 'monthly', InvoiceService::APPEND_SERVICE, $invoice->id)
            : $invoice->addService($this->service->fresh());

        $this->assertSame([$invoice->id], $this->payable());
        $this->assertSame(Invoice::STATUS_CANCELLED, $upgrade->fresh()->status);
    }

    /** The task reads its list first: the customer can ask for an upgrade before the turn of the service comes. */
    public function test_the_scheduled_task_keeps_an_upgrade_asked_for_while_it_runs(): void
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $upgrade = null;
        // Another request gets the lock of the service first: its work is over when the task gets it.
        DB::connection()->beforeExecuting(function (string $query) use (&$upgrade) {
            if ($upgrade === null && str_contains($query, '`services`') && str_ends_with($query, 'for update')) {
                $upgrade = false;
                $upgrade = InvoiceService::createInvoiceFromUpgrade($this->service->fresh(), $this->big);
            }
        });

        $invoice = ServiceService::createScheduledRenewalInvoice($this->service->fresh());

        $this->assertSame($upgrade->id, $invoice->id);
        $this->assertSame([$upgrade->id], $this->payable());
    }

    public function test_the_only_invoice_of_a_service_is_left_alone(): void
    {
        $renewal = $this->renewal();

        $this->renew();
        $this->artisan('services:renewals')->run();

        $this->assertSame([$renewal->id], $this->payable());
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, InvoiceLog::where('invoice_id', $renewal->id)->where('status', InvoiceLog::ADD_LINE)->count());
    }

    private function serviceOf(Product $product): Service
    {
        $service = $this->createServiceModel($this->customer->id, prices: []);
        $service->update(['billing' => 'monthly', 'product_id' => $product->id]);

        return $service->fresh();
    }

    private function renewal(): Invoice
    {
        $this->service->update(['expires_at' => now()->addDays(2)->startOfMinute()]);
        $this->artisan('services:renewals')->run();

        return Invoice::findOrFail($this->service->fresh()->invoice_id);
    }

    private function upgrade(Product $product): Invoice
    {
        $this->actingAs($this->customer)->get(route('front.services.upgrade_process', ['service' => $this->service->uuid, 'product' => $product->id]))->assertSessionMissing('error')->assertRedirect();

        return Upgrade::where('service_id', $this->service->id)->latest('id')->firstOrFail()->invoice;
    }

    private function renew(): void
    {
        $this->actingAs($this->customer)->get(route('front.services.renew', ['service' => $this->service->uuid, 'gateway' => 'balance']))->assertSessionMissing('error')->assertRedirect();
    }

    /** @return array<int, float> the totals debited, by invoice id */
    private function automaticPayment(): array
    {
        app(PaymentTypeService::class)->add(RecordingSourcesGatewayType::UUID, RecordingSourcesGatewayType::class);
        Gateway::create(['uuid' => RecordingSourcesGatewayType::UUID, 'name' => 'Recording', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        Cache::forget('payment_methods_'.$this->customer->id);
        RecordingSourcesGatewayType::$debits = [];
        Subscription::createOrUpdateForService($this->service->fresh(), 'src_'.$this->customer->id)->update(['billing_day' => now()->day]);

        $this->artisan('services:notify-expiration')->run();

        return RecordingSourcesGatewayType::$debits;
    }

    /** @return array<int, int> */
    private function payable(): array
    {
        return Invoice::where('customer_id', $this->customer->id)->orderBy('id')->get()->filter->canPay()->pluck('id')->values()->all();
    }

    private function assertCustomerReads(Invoice $invoice, string $message): void
    {
        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->actingAs($this->customer)->get(route('front.invoices.show', $invoice))->assertOk()->assertSee(__($message));
        // The invoice page leaves an output buffer open, as in Client\InvoiceControllerTest::test_invoices_can_show.
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        $this->get(route('front.invoices.pay', ['invoice' => $invoice, 'gateway' => 'balance']))->assertSessionHas('error', __($message));
        $this->flushSession();
    }
}
