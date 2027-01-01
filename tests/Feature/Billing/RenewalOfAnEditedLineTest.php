<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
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
