<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use App\Services\Store\GatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\Gateway\GatewayTestHelpers;
use Tests\TestCase;

/** Staff change the renewal line of a draft to 10, then validate it: that invoice is the one the customer renews with. */
class RenewalOfAnEditedLineTest extends TestCase
{
    use GatewayTestHelpers;
    use RefreshDatabase;

    private const PRICES = ['monthly' => 25, 'quarterly' => 70, 'semiannually' => 130, 'annually' => 240];

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->createGateway('balance');
        GatewayService::forgotAvailable();
        $this->customer = Customer::factory()->create();
        $this->customer->markEmailAsVerified();
    }

    /** @param  bool  $withoutItsCycle  as the form left the line before it kept the cycle */
    #[TestWith(['proforma', 'monthly', false])]
    #[TestWith(['invoice', 'monthly', false])]
    #[TestWith(['proforma', 'monthly', true])]
    #[TestWith(['invoice', 'monthly', true])]
    #[TestWith(['proforma', 'annually', true])]
    public function test_the_customer_renews_with_the_invoice_staff_validated(string $mode, string $billing, bool $withoutItsCycle): void
    {
        $invoice = $this->validatedInvoice($mode, $billing, $withoutItsCycle);

        $this->asCustomer()->get(route('front.services.renew', ['service' => $this->service, 'gateway' => 'balance']))
            ->assertRedirect()->assertSessionMissing('error');

        $this->assertSame([[$invoice->id, 10.0]], $this->payable());
        $this->assertSame($invoice->id, $this->service->fresh()->invoice_id);
    }

    /** Two quarters are as long as a semester: each cycle is told apart from the one twice as long. */
    #[TestWith(['monthly', 'quarterly', false])]
    #[TestWith(['monthly', 'quarterly', true])]
    #[TestWith(['quarterly', 'semiannually', true])]
    #[TestWith(['semiannually', 'annually', true])]
    #[TestWith(['quarterly', 'monthly', true])]
    public function test_a_renewal_for_another_cycle_has_the_price_of_that_cycle(string $billed, string $asked, bool $withoutItsCycle): void
    {
        $invoice = $this->validatedInvoice('proforma', $billed, $withoutItsCycle);

        $this->changeCycle($asked)->assertRedirect()->assertSessionMissing('error')->assertSessionHasNoErrors();

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertSame([[$this->service->fresh()->invoice_id, (float) self::PRICES[$asked]]], $this->payable());
    }

    /** The cycle chosen meanwhile applies from the next renewal. */
    #[TestWith(['monthly', 'annually', 1, false, 'paid'])]
    #[TestWith(['monthly', 'annually', 1, false, 'moved first'])]
    #[TestWith(['monthly', 'annually', 1, true, 'paid'])]
    #[TestWith(['monthly', 'annually', 1, true, 'delivered later'])]
    #[TestWith(['monthly', 'annually', 1, true, 'failed first'])]
    #[TestWith(['monthly', 'annually', 1, true, 'replaced first'])]
    #[TestWith(['quarterly', 'semiannually', 3, true, 'paid'])]
    #[TestWith(['annually', 'monthly', 12, true, 'paid'])]
    public function test_a_renewal_line_is_delivered_for_the_period_it_was_billed_for(string $billed, string $chosen, int $months, bool $withoutItsCycle, string $payment): void
    {
        $invoice = $this->validatedInvoice('proforma', $billed, $withoutItsCycle);
        if ($payment === 'moved first') {
            $this->service->fresh()->update(['expires_at' => now()->addDays(8)]);
        }
        $end = $this->service->fresh()->expires_at->addMonths($months)->toDateTimeString();
        $this->asCustomer()->post(route('front.services.billing', $this->service), ['billing' => $chosen])->assertSessionHas('success');

        if ($payment === 'delivered later') {
            Invoice::whereKey($invoice->id)->toBase()->update(['status' => Invoice::STATUS_PAID]);
            $this->artisan('invoices:delivery')->run();
        } else {
            match ($payment) {
                'failed first' => $invoice->fail(),
                'replaced first' => ServiceService::createRenewalInvoice($this->service->fresh(), $chosen),
                default => null,
            };
            $this->assertTrue($invoice->fresh()->complete(allowClosed: true));
        }

        $this->assertSame([Invoice::STATUS_PAID, 10.0], [$invoice->fresh()->status, (float) $invoice->fresh()->total]);
        $this->assertSame([$chosen, 1, $end], $this->renewed($this->service));
    }

    public function test_each_line_of_an_invoice_is_delivered_for_its_own_period(): void
    {
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD']);
        $invoice = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'Draft');
        $services = collect(['monthly' => 1, 'quarterly' => 3])->map(function (int $months, string $billing) use ($invoice) {
            $service = $this->createServiceModel($this->customer->id, prices: self::PRICES)->refresh();
            $service->update(['billing' => $billing, 'expires_at' => now()->addDays(3)]);
            $invoice->addService($service);

            return [$service, [$billing, 1, $service->fresh()->expires_at->addMonths($months)->toDateTimeString()]];
        });
        $invoice->items()->toBase()->update(['data' => '[]']);
        $invoice->fresh()->update(['status' => Invoice::STATUS_PENDING]);

        $this->assertTrue($invoice->fresh()->complete());

        $services->each(fn (array $expected) => $this->assertSame($expected[1], $this->renewed($expected[0])));
    }

    /** Nothing recorded tells the period of the line any more. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_line_whose_period_is_not_recorded_follows_the_cycle_of_its_service(bool $recorded): void
    {
        $invoice = $this->validatedInvoice('proforma', 'quarterly', true);
        $recorded ? $this->service->fresh()->update(['expires_at' => now()->addDays(8)]) : $this->service->serviceRenewals()->forceDelete();
        $end = $this->service->fresh()->expires_at->addMonths(3)->toDateTimeString();

        $this->assertTrue($invoice->fresh()->complete());

        $this->assertSame(['quarterly', 1, $end], $this->renewed($this->service));
    }

    /** An extension records the end of a period one cycle away, without the next billing date: two quarters or a semester. */
    public function test_a_period_recorded_by_an_extension_is_not_taken_for_a_shorter_cycle(): void
    {
        $invoice = $this->validatedInvoice('proforma', 'semiannually', true);
        $end = $this->recordedByAnExtension(6);

        $this->assertTrue($invoice->fresh()->complete());

        $this->assertSame(['semiannually', 1, $end], $this->renewed($this->service));
    }

    public function test_a_shorter_cycle_is_not_renewed_with_the_invoice_of_a_period_recorded_by_an_extension(): void
    {
        $invoice = $this->validatedInvoice('proforma', 'semiannually', true);
        $this->recordedByAnExtension(6);

        $this->changeCycle('quarterly')->assertSessionMissing('error')->assertSessionHasNoErrors();

        $this->assertSame(Invoice::STATUS_CANCELLED, $invoice->fresh()->status);
        $this->assertSame([[$this->service->fresh()->invoice_id, (float) self::PRICES['quarterly']]], $this->payable());
    }

    private function recordedByAnExtension(int $months): string
    {
        $end = $this->service->fresh()->expires_at->addMonths($months);
        $this->service->serviceRenewals()->sole()->update(['end_date' => $end, 'next_billing_on' => null]);

        return $end->toDateTimeString();
    }

    private function validatedInvoice(string $mode, string $billing, bool $withoutItsCycle): Invoice
    {
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => $mode]);
        $this->service = $this->createServiceModel($this->customer->id, prices: self::PRICES)->refresh();
        $this->service->update(['billing' => $billing, 'expires_at' => now()->addDays(3)]);
        $draft = InvoiceService::createFreshInvoice($this->customer->id, 'USD', 'Draft');
        $draft->addService($this->service);
        $line = $draft->items()->sole();
        $this->performAdminAction('PATCH', route('admin.invoices.updateitem', [$draft, $line]), [
            'name' => $line->name, 'description' => $line->description, 'quantity' => 1, 'coupon_id' => 'none',
            'unit_price_ht' => 10, 'unit_price_ttc' => 10, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
        ])->assertSessionHas('success');
        if ($withoutItsCycle) {
            InvoiceItem::whereKey($line->id)->toBase()->update(['data' => '[]']);
        }
        $this->performAdminAction('POST', route('admin.invoices.validate', $draft))->assertSessionHas('success');
        $this->assertSame([[$draft->id, 10.0]], $this->payable());

        return $draft->fresh();
    }

    /** @return array{0: string, 1: int, 2: string} */
    private function renewed(Service $service): array
    {
        $service = $service->fresh();

        return [$service->billing, (int) $service->renewals, $service->expires_at->toDateTimeString()];
    }

    private function changeCycle(string $billing): TestResponse
    {
        return $this->asCustomer()->post(route('front.services.billing', $this->service), ['billing' => $billing, 'gateway' => 'balance', 'pay' => '1']);
    }

    /** Staff acted before in the same test. */
    private function asCustomer(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->customer, 'web');
    }

    /** @return array<int, array{0: int, 1: float}> */
    private function payable(): array
    {
        return Invoice::where('customer_id', $this->customer->id)->orderBy('id')->get()->filter->canPay()
            ->map(fn (Invoice $invoice) => [$invoice->id, (float) $invoice->total])->values()->all();
    }
}
