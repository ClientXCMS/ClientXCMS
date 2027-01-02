<?php

namespace Tests\Feature\Billing;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Contracts\Billing\InvoiceItemInterface;
use App\Core\Gateway\StripeType;
use App\DTO\Core\Gateway\GatewayPayInvoiceResultDTO;
use App\Events\Core\Invoice\InvoiceCancelled;
use App\Events\Core\Invoice\InvoiceCreated;
use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\CustomItem;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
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
use App\Services\Store\TaxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\Fixtures\Gateway\RecordingSourcesGatewayType;
use Tests\Fixtures\Gateway\StripeAccountStub;
use Tests\TestCase;

/** An invoice bills several services: when one of them is billed elsewhere, the customer owes the same for the others. */
class GroupedInvoiceTest extends TestCase
{
    use GatewayTestHelpers;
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

        $end === 'renewal removed by staff' ? $this->performAdminAction('POST', route('admin.services.renew', $service))->assertSessionHas('success') : $this->end($service, $end);

        $rest = $this->restOf($grouped);
        $this->assertAmounts($rest, 31.72, 5.08, 36.80);
        $this->assertSame($rest->id, $this->kept->fresh()->invoice_id);
        $this->assertSame([$this->kept->id], ServiceRenewals::where('invoice_id', $rest->id)->where('status', ServiceRenewals::STATUS_PENDING)->pluck('service_id')->all());
        $this->assertNull(Service::withTrashed()->find($service->id)->invoice_id);
    }

    /** What the invoice bills besides the service that ends stays due there, until that service can be taken off it. */
    #[TestWith(['page opened', 'cancelled'])]
    #[TestWith(['page opened', 'cancelled at its end'])]
    #[TestWith(['page opened', 'expired'])]
    #[TestWith(['page opened', 'deleted'])]
    #[TestWith(['settled another way', 'cancelled'])]
    #[TestWith(['delivered', 'cancelled'])]
    public function test_an_invoice_that_must_not_change_outlives_one_of_its_services(string $state, string $end): void
    {
        $grouped = $this->grouped('invoice');
        match ($state) {
            'page opened' => $this->openPage($grouped),
            'settled another way' => $grouped->fresh()->update(['balance' => 2]),
            'delivered' => $grouped->items->where('type', 'renewal')->last()->update(['delivered_at' => now()]),
        };
        $expected = $grouped->fresh()->only('status', 'total', 'balance');

        $this->end($this->moved, $end);

        $this->assertSame([$expected, [$grouped->id]], [$grouped->fresh()->only('status', 'total', 'balance'), $this->payable()]);
        $this->assertSame([null, $grouped->id], [Service::withTrashed()->find($this->moved->id)->invoice_id, $this->kept->fresh()->invoice_id]);
    }

    public function test_staff_read_that_a_renewal_stays_on_an_invoice_that_must_not_change(): void
    {
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);

        $this->performAdminAction('POST', route('admin.services.renew', $this->moved))->assertSessionHas('error', __('provisioning.admin.services.renewals.kept'));

        $this->assertSame([[$grouped->id], $grouped->id], [$this->payable(), $this->moved->fresh()->invoice_id]);
        $this->assertSame(2, ServiceRenewals::where('invoice_id', $grouped->id)->where('status', ServiceRenewals::STATUS_PENDING)->count());
    }

    /** @return array<string, array{string, string}> */
    public static function paymentsThatStart(): array
    {
        $cases = [];
        foreach (['cancelled', 'cancelled at its end', 'deleted', 'paid on another invoice'] as $change) {
            $cases["read once its page expired, $change"] = ['read', $change];
            $cases["read by the client API once its page expired, $change"] = ['client API read', $change];
            foreach (['page', 'balance', 'balance page', 'saved method', 'client API page', 'client API balance'] as $payment) {
                $cases["$payment, $change"] = [$payment, $change];
            }
        }

        return $cases;
    }

    /** The customer reads the amount of what is still due before anything is paid. */
    #[DataProvider('paymentsThatStart')]
    public function test_what_is_no_longer_due_leaves_the_invoice_before_a_payment(string $payment, string $change): void
    {
        $this->acceptSavedMethods();
        Setting::updateSettings(['allow_add_balance_to_invoices' => true]);
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);
        $change === 'paid on another invoice' ? $this->payApart($this->moved) : $this->end($this->moved, $change);
        $this->assertSame([$grouped->id], $this->payable());
        $balance = (float) $this->customer->fresh()->balance;

        str_starts_with($payment, 'client API') || $this->actingAs($this->customer->fresh());
        str_ends_with($payment, 'read') && $this->travel(25)->hours();
        match ($payment) {
            'read' => $this->get(route('front.invoices.show', $grouped))->assertOk()->assertSee(__('client.invoices.replaced')),
            'client API read' => $this->apiAsCustomer()->getJson('/api/client/invoices/'.$grouped->uuid)->assertOk()->assertJsonPath('data.status', Invoice::STATUS_CANCELLED),
            'page' => $this->get(route('front.invoices.pay', [$grouped, RecordingSourcesGatewayType::UUID]))->assertRedirect(route('front.invoices.show', $grouped))->assertSessionHas('error', __('client.invoices.replaced')),
            'balance' => $this->post(route('front.invoices.balance', $grouped), ['amount' => 46.40])->assertSessionHas('error', __('client.invoices.replaced')),
            'balance page' => $this->get(route('front.invoices.pay', [$grouped, 'balance']))->assertSessionHas('error', __('client.invoices.replaced')),
            'saved method' => $this->post(route('front.payment-methods.pay', $grouped), ['paymentmethod' => 'src_'.$this->customer->id])->assertSessionHas('error', __('client.invoices.replaced')),
            'client API page' => $this->apiAsCustomer()->postJson('/api/client/invoices/'.$grouped->uuid.'/pay/balance')->assertStatus(400)->assertJson(['error' => __('client.invoices.replaced')]),
            'client API balance' => $this->apiAsCustomer()->postJson('/api/client/invoices/'.$grouped->uuid.'/balance', ['amount' => 46.40])->assertStatus(400)->assertJson(['error' => __('client.invoices.replaced')]),
        };
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        $this->assertAmounts($this->restOf($grouped), 31.72, 5.08, 36.80);
        $this->assertSame([[], $balance], [RecordingSourcesGatewayType::$debits, (float) $this->customer->fresh()->balance]);
    }

    /** The subscription of a service pays what this service owes, and nothing of a period that is already paid. */
    #[TestWith([2])]
    #[TestWith([26])]
    public function test_the_automatic_payment_leaves_out_a_period_paid_on_another_invoice(int $hours): void
    {
        $this->acceptSavedMethods();
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);
        $this->payApart($this->moved);
        $this->travel($hours)->hours();

        $result = Subscription::createOrUpdateForService($this->kept->fresh(), 'src_'.$this->customer->id)->tryRenew();

        $rest = $this->restOf($grouped);
        $this->assertSame([[$rest->id => 36.80], $rest->id], [RecordingSourcesGatewayType::$debits, $result->invoice->id]);
    }

    #[TestWith(['same cycle'])]
    #[TestWith(['cycle asked for'])]
    public function test_the_renew_button_pays_what_is_still_due(string $asked): void
    {
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);
        $this->payApart($this->moved);

        $this->actingAs($this->customer->fresh());
        $asked === 'same cycle' ? $this->get(route('front.services.renew', [$this->kept, 'balance'])) : $this->post(route('front.services.billing', $this->kept), ['billing' => 'monthly', 'gateway' => 'balance', 'pay' => 1]);

        $rest = Invoice::where('customer_id', $this->customer->id)->latest('id')->first();
        $this->assertSame([Invoice::STATUS_CANCELLED, 1], [$grouped->fresh()->status, $rest->logs()->where('status', InvoiceLog::PAY_INVOICE)->count()]);
        $this->assertAmounts($rest, 31.72, 5.08, 36.80);
    }

    /** What the customer pays on the page that is open stays what they read there. */
    #[TestWith(['deleted'])]
    #[TestWith(['paid on another invoice'])]
    public function test_an_invoice_read_while_its_page_is_open_stays_as_it_is(string $change): void
    {
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);
        $change === 'deleted' ? $this->end($this->moved, $change) : $this->payApart($this->moved);

        $this->assertTrue($grouped->fresh()->upToDate()->is($grouped));

        $this->assertSame([$grouped->id], $this->payable());
    }

    /** A period paid before the invoice was made, or a line given already, says nothing of what it bills. */
    #[TestWith(['renewed before'])]
    #[TestWith(['line delivered'])]
    #[TestWith(['upgrade asked for after a cancellation'])]
    public function test_an_invoice_that_is_still_due_is_paid(string $case): void
    {
        $case === 'renewed before' && $this->payApart($this->moved);
        $this->travel(1)->minutes();
        if ($case === 'upgrade asked for after a cancellation') {
            $this->end($this->moved, 'cancelled at its end');
            $invoice = $this->upgrade($this->moved);
            $this->assertSame(['renewal', 'upgrade'], $invoice->items->pluck('type')->all());
            Service::whereKey($this->moved->id)->update(['invoice_id' => null]);
        } else {
            $invoice = $this->grouped('invoice');
        }
        if ($case === 'line delivered') {
            $invoice->items()->where('type', 'renewal')->where('related_id', $this->moved->id)->update(['delivered_at' => now()]);
            $this->payApart($this->moved);
        }

        $this->assertNull($invoice->fresh()->refusePayment());

        $this->assertTrue($invoice->fresh()->canPay());
    }

    /** The saved method refused meanwhile is not asked again for a period that was paid. */
    public function test_a_saved_method_is_not_asked_for_what_is_no_longer_due(): void
    {
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);
        $this->payApart($this->moved);
        SavedPaymentService::recordTaken($grouped, 'stripe', 'pi_1');
        $this->assertSame([$grouped->id], $this->payable());

        $this->assertThrows(fn () => SavedPaymentService::attempt($grouped->fresh(), 'stripe'), WrongPaymentException::class);
    }

    /** The page opened before the change still settles the whole invoice: what it gives is known. */
    #[TestWith(['deleted'])]
    #[TestWith(['paid on another invoice'])]
    public function test_a_page_opened_before_the_change_settles_the_whole_invoice(string $change): void
    {
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);
        $change === 'paid on another invoice' ? $this->payApart($this->moved) : $this->end($this->moved, $change);
        $before = Service::withTrashed()->find($this->moved->id)->expires_at;

        $this->assertTrue($grouped->fresh()->complete());
        $this->artisan('invoices:delivery')->run();

        $this->assertEquals([$this->kept->expires_at->copy()->addMonth(), $change === 'deleted' ? $before : $before->copy()->addMonth()], [$this->kept->fresh()->expires_at, Service::withTrashed()->find($this->moved->id)->expires_at]);
        $this->assertSame($change === 'deleted' ? 1 : 0, $grouped->logs()->where('status', InvoiceLog::DELIVERY_REFUSED)->count());
    }

    /** Whatever changes the invoice holds every service that it bills, so that a payment made for one of them waits. */
    public function test_a_service_billed_by_its_line_only_is_held_with_the_invoice(): void
    {
        $upgraded = $this->serviceOf($this->small);
        $upgrade = Upgrade::create(['service_id' => $upgraded->id, 'old_product_id' => $this->small->id, 'new_product_id' => $this->big->id, 'customer_id' => $this->customer->id]);
        $grouped = $this->grouped('proforma');
        $upgrade->update(['invoice_id' => $grouped->id]);
        ServiceRenewals::where('invoice_id', $grouped->id)->delete();
        Service::where('invoice_id', $grouped->id)->update(['invoice_id' => null]);
        $held = [];
        DB::listen(function ($query) use (&$held) {
            if (str_contains($query->sql, 'from `services`') && str_contains($query->sql, 'for update')) {
                preg_match('/in \(([\d, ]+)\)/', $query->sql, $ids);
                $held[] = array_map('intval', explode(', ', $ids[1] ?? ''));
            }
        });

        $grouped->holdingServices(fn () => null);

        $this->assertSame([[$this->moved->id, $this->kept->id, $upgraded->id]], $held);
    }

    /** The customer changes their mind: the period is due again where it was billed. */
    public function test_a_cancellation_undone_leaves_the_invoice_as_it_was(): void
    {
        $grouped = $this->grouped('invoice');
        $this->openPage($grouped);
        $this->end($this->moved, 'cancelled at its end');
        $this->moved->fresh()->uncancel();
        $this->travel(25)->hours();

        $this->assertNull($grouped->fresh()->refusePayment());

        $this->assertSame([$grouped->id], $this->payable());
        $this->assertSame($grouped->id, ServiceService::createRenewalInvoice($this->moved->fresh(), 'monthly')->id);
    }

    /** Asked for after the cancellation at the end of the period, a renewal is due. */
    public function test_a_renewal_asked_for_after_a_cancellation_is_due(): void
    {
        $this->moved->cancel('No longer needed', $this->moved->expires_at, false);
        $renewal = ServiceService::createRenewalInvoice($this->moved->fresh(), 'monthly');
        $this->assertNull($renewal->refusePayment());
        $renewal->fail();

        $this->assertNull($renewal->fresh()->refusePayment());
    }

    /** A part of it is delivered already: the team decides what becomes of the rest. */
    public function test_an_invoice_that_cannot_be_split_is_not_paid_with_what_is_no_longer_due(): void
    {
        $grouped = $this->grouped('invoice');
        $grouped->items->where('type', 'renewal')->last()->update(['delivered_at' => now()]);
        $this->end($this->moved, 'deleted');

        $this->assertSame([__('client.invoices.outdated'), false], [$grouped->fresh()->refusePayment(), $grouped->fresh()->addBalance(46.40)]);

        $this->assertSame([$grouped->id], $this->payable());
    }

    /** A transfer can name the former invoice: staff mark that one as paid. */
    #[TestWith(['proforma', 'once'])]
    #[TestWith(['invoice', 'once'])]
    #[TestWith(['proforma', 'twice'])]
    #[TestWith(['proforma', 'with an upgrade'])]
    public function test_what_replaced_an_invoice_is_not_due_once_staff_mark_it_as_paid(string $billingMode, string $replaced): void
    {
        $upgrade = Upgrade::create(['service_id' => $this->kept->id, 'old_product_id' => $this->kept->product_id, 'new_product_id' => $this->big->id, 'customer_id' => $this->customer->id]);
        $grouped = $this->grouped($billingMode, function (Invoice $draft) use ($replaced, $upgrade) {
            $replaced === 'with an upgrade' && $upgrade->update(['invoice_id' => $draft->id]) && $this->line($draft, ['type' => 'upgrade', 'related_id' => $upgrade->id, 'unit_price_ht' => 2]);
        });
        $this->assertTrue($grouped->fresh()->stopBilling($this->moved));
        $rest = $this->restOf($grouped);
        $replaced === 'twice' && $this->assertTrue($rest->stopBilling($this->kept));
        $last = Invoice::findOrFail($this->payable()[0]);
        $announced = $this->announced();

        $grouped->fresh()->complete(false, allowClosed: true);
        $this->artisan('invoices:delivery')->run();

        $this->assertSame([[], []], [$this->payable(), $announced->getArrayCopy()]);
        $this->assertSame(['period_paid_on', 'replaces'], array_keys($last->fresh()->linkNotices()));
        foreach ([$this->moved, $this->kept] as $service) {
            $this->assertEquals($service->expires_at->copy()->addMonth(), $service->fresh()->expires_at);
        }
        $this->assertSame($replaced === 'with an upgrade' ? $this->big->id : $this->kept->product_id, $this->kept->fresh()->product_id);
    }

    /** The customer changes one service while the other one, read just before, ends. */
    #[TestWith(['cancelled'])]
    #[TestWith(['cancelled at its end'])]
    #[TestWith(['expired'])]
    #[TestWith(['deleted'])]
    public function test_a_service_that_ends_while_the_invoice_is_replaced_is_no_longer_due(string $end): void
    {
        $grouped = $this->grouped('invoice');
        $read = $this->moved->fresh()->load('invoice');
        $upgrade = $this->upgrade($this->kept);

        $this->end($read, $end, asRead: true);

        $this->assertAmounts($this->restOf($grouped, $upgrade), 8.72, 0.48, 9.20);
        $this->assertNull(Service::withTrashed()->whereKey($this->moved->id)->value('invoice_id'));
    }

    #[TestWith(['bills more'])]
    #[TestWith(['bills a line twice'])]
    #[TestWith(['bills another line at the same price'])]
    #[TestWith(['bills more of a line'])]
    #[TestWith(['bills a line at another price'])]
    #[TestWith(['bills a line with other setup fees'])]
    #[TestWith(['payment taken'])]
    #[TestWith(['partly settled'])]
    #[TestWith(['paid'])]
    public function test_what_replaced_an_invoice_stays_due_when_it_bills_more_or_is_being_paid(string $state): void
    {
        $grouped = $this->grouped('proforma');
        $this->assertTrue($grouped->fresh()->stopBilling($this->moved));
        $rest = $this->restOf($grouped);
        match ($state) {
            'bills more' => $this->line($rest, ['type' => 'custom_item', 'related_id' => CustomItem::create(['name' => 'More', 'description' => ''])->id, 'unit_price_ht' => 5]),
            'bills a line twice' => $rest->items->firstWhere('type', 'custom_item')->replicate()->save(),
            'bills another line at the same price' => $rest->items->firstWhere('type', 'custom_item')->update(['name' => 'Another line']),
            'bills more of a line' => $rest->items->firstWhere('type', 'custom_item')->update(['quantity' => 4]),
            'bills a line at another price' => $rest->items->firstWhere('type', 'custom_item')->update(['unit_price_ht' => 2.5]),
            'bills a line with other setup fees' => $rest->items->firstWhere('type', 'custom_item')->update(['unit_setup_ht' => 2]),
            'payment taken' => SavedPaymentService::recordTaken($rest, 'stripe', 'pi_1'),
            'partly settled' => Invoice::whereKey($rest->id)->update(['balance' => 2]),
            'paid' => $rest->complete(),
        };

        $grouped->fresh()->closePaidReplacements();

        $this->assertSame($state === 'paid' ? Invoice::STATUS_PAID : Invoice::STATUS_PENDING, $rest->fresh()->status);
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

    /** Its provider may have taken that payment: the next request asks for it, and nothing else is charged. */
    #[TestWith(['cancelled', 'read'])]
    #[TestWith(['cancelled', 'page'])]
    #[TestWith(['cancelled', null])]
    #[TestWith(['paid on another invoice', 'read'])]
    #[TestWith(['paid on another invoice', 'page'])]
    #[TestWith(['paid on another invoice', null])]
    #[TestWith(['cancelled', null, 30])]
    public function test_a_saved_payment_without_an_answer_settles_the_invoice_it_was_asked_for(string $change, ?string $then, int $hours = 0): void
    {
        $stripe = $this->stripeAccount();
        $grouped = $this->grouped('invoice');
        $stripe->answers = false;
        $this->assertFalse($this->chargeByStripe($grouped)->success);
        $stripe->answers = true;

        $change === 'paid on another invoice' ? $this->payApart($this->moved) : $this->end($this->moved, $change);
        $this->actingAs($this->customer->fresh());
        match ($then) {
            'read' => $this->get(route('front.invoices.show', $grouped))->assertOk(),
            'page' => $this->get(route('front.invoices.pay', [$grouped, 'stripe']))->assertSessionHas('error', __('store.checkout.payment_in_progress')),
            null => null,
        };
        while (ob_get_level() > 1) {
            ob_end_clean();
        }
        $this->assertSame([$grouped->id], $this->payable());
        $this->travel($hours)->hours();

        $this->assertTrue($this->chargeByStripe($grouped)->success);
        $this->assertSame([[], Invoice::STATUS_PAID, 'pi_1'], [$this->payable(), ...array_values($grouped->fresh()->only('status', 'external_id'))]);
        $this->assertCount(1, $stripe->charges);
    }

    public function test_an_invoice_is_replaced_once_its_provider_knows_nothing_of_the_payment(): void
    {
        $stripe = $this->stripeAccount();
        $grouped = $this->grouped('invoice');
        $stripe->reachable = false;
        $this->chargeByStripe($grouped);
        $stripe->reachable = true;
        $this->end($this->moved, 'cancelled');

        // Stripe can still receive the first request.
        $this->travel(10)->minutes();
        $this->assertSame(__('store.checkout.payment_in_progress'), $this->chargeByStripe($grouped)->message);
        $this->assertSame([$grouped->id], $this->payable());

        $this->travel(50)->minutes();
        $this->assertSame(__('client.invoices.replaced'), $this->chargeByStripe($grouped)->message);
        $this->assertSame([], $stripe->intents);
        $rest = $this->restOf($grouped);
        $this->assertTrue($this->chargeByStripe($rest)->success);
        $this->assertSame([[], [3680]], [$this->payable(), array_column($stripe->intents, 'amount')]);
    }

    /** Only the gateway asked for the payment can look for it: another one waits. */
    #[TestWith([23, ''])]
    #[TestWith([23, '-cst_1'])]
    #[TestWith([25, ''])]
    #[TestWith([25, '-cst_1'])]
    public function test_a_saved_payment_without_an_answer_holds_the_invoice_for_a_day(int $hours, string $account): void
    {
        $stripe = $this->stripeAccount();
        $grouped = $this->grouped('invoice');
        $grouped->attachMetadata('saved_payment_attempt_mollie', now()->getTimestampMs().$account);
        $this->end($this->moved, 'cancelled');
        $this->travel($hours)->hours();

        $message = rescue(fn () => $this->chargeByStripe($grouped)->message, fn (\Throwable $e) => $e->getMessage(), false);

        $this->assertSame([__($hours === 23 ? 'store.checkout.payment_in_progress' : 'client.invoices.replaced'), []], [$message, $stripe->charges]);
        $this->assertSame($hours === 23, $this->payable() === [$grouped->id]);
    }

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

    /** An issued invoice takes no line any more: the renewal asked for is not recorded, and the first invoice stays due. */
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

    private function openPage(Invoice $invoice): void
    {
        InvoiceLog::log($invoice, InvoiceLog::PAY_INVOICE, ['gateway' => 'stripe']);
    }

    private function end(Service $service, string $end, bool $asRead = false): void
    {
        $service = $asRead ? $service : $service->fresh();
        match ($end) {
            'cancelled' => $service->cancel('No longer needed', now(), true),
            'cancelled at its end' => $service->cancel('No longer needed', $service->expires_at, false),
            'expired' => $service->expire(true),
            'deleted' => $service->delete(),
        };
    }

    /** The customer asks for three months at once, and pays them. */
    private function payApart(Service $service): void
    {
        $this->travel(1)->minutes();
        $apart = ServiceService::createRenewalInvoice($service->fresh(), 'quarterly');
        $this->assertTrue($apart->fresh()->addBalance((float) $apart->total));
        $this->artisan('invoices:delivery')->run();
        $this->assertEquals($service->expires_at->copy()->addMonths(3), $service->fresh()->expires_at);
    }

    private function acceptSavedMethods(): void
    {
        app(PaymentTypeService::class)->add(RecordingSourcesGatewayType::UUID, RecordingSourcesGatewayType::class);
        Gateway::updateOrCreate(['uuid' => RecordingSourcesGatewayType::UUID], ['name' => 'Recording', 'status' => 'active', 'minimal_amount' => 0]);
        GatewayService::forgotAvailable();
        RecordingSourcesGatewayType::$debits = [];
    }

    private function apiAsCustomer(): static
    {
        return $this->withToken($this->customer->createToken('api', ['client-api'])->plainTextToken);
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

    private function stripeAccount(): StripeAccountStub
    {
        $this->createGateway('stripe');
        $this->setEnvValue('STRIPE_PRIVATE_KEY', 'sk_test_proof');
        $this->setEnvValue('STRIPE_PUBLIC_KEY', 'pk_test_proof');
        ApiRequestor::setHttpClient($stripe = new StripeAccountStub);

        return $stripe;
    }

    private function chargeByStripe(Invoice $invoice): GatewayPayInvoiceResultDTO
    {
        return SavedPaymentService::charge(Invoice::find($invoice->id), new StripeType, new PaymentMethodSourceDTO('card_1', 'visa', '4242', '12', '30', $this->customer->id, 'stripe'));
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
