<?php

namespace Tests\Feature\Billing;

use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Provisioning\Service;
use App\Services\Provisioning\ServiceService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** A customer who comes back from the page of a payment provider without paying finds the invoice as it was, still to pay. */
class PaymentPageLeftTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Service $service;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        Setting::updateSettings(['store_vat_enabled' => false, 'store_currency' => 'USD', 'billing_mode' => 'proforma']);
        $this->customer = Customer::factory()->create(['balance' => 100]);
        $this->service = $this->createServiceModel($this->customer->id)->refresh();
        $this->invoice = ServiceService::createRenewalInvoice($this->service, 'monthly')->fresh();
    }

    #[TestWith([Invoice::STATUS_PAID])]
    #[TestWith([Invoice::STATUS_REFUNDED])]
    #[TestWith([Invoice::STATUS_CANCELLED])]
    #[TestWith([Invoice::STATUS_DRAFT])]
    public function test_an_invoice_that_waits_for_no_payment_stays_as_it_is(string $status): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => $status]);
        $before = $this->stored();
        $this->travel(1)->minutes();

        $response = $this->leave();

        $this->assertEquals($before, $this->stored());
        $response->assertRedirect(route('front.invoices.show', $this->invoice))->assertSessionMissing('warning');
    }

    #[TestWith([Invoice::STATUS_PENDING])]
    #[TestWith([Invoice::STATUS_FAILED])]
    public function test_an_invoice_still_to_pay_waits_for_its_payment(string $status): void
    {
        $this->assertTrue($this->invoice->addBalance(4));
        DB::table('invoices')->where('id', $this->invoice->id)->update(['status' => $status]);
        $before = $this->stored();
        $this->travel(1)->minutes();
        $this->actingAs($this->customer);
        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes) {
            if (! str_starts_with($query->sql, 'select')) {
                $writes[] = $query->sql;
            }
        });

        $response = $this->leave();

        $this->assertSame([], $writes);
        $this->assertEquals($before, $this->stored());
        $response->assertRedirect(route('front.invoices.show', $this->invoice))->assertSessionHas('warning', __('store.checkout.payment_not_completed'));
    }

    public function test_the_customer_reads_that_the_invoice_is_still_to_pay_and_pays_it_another_way(): void
    {
        Gateway::firstOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active']);
        Cache::forget('gateways');
        $pay = route('front.invoices.pay', ['invoice' => $this->invoice, 'gateway' => 'balance']);

        $this->followingRedirects()->actingAs($this->customer)->get($this->cancelAddress())
            ->assertOk()->assertSee(__('store.checkout.payment_not_completed'))->assertSee($pay, false);
        $this->followingRedirects()->get($pay)->assertOk();
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        $this->assertSame(Invoice::STATUS_PAID, $this->invoice->fresh()->status);
    }

    public function test_the_balance_pays_an_invoice_once_it_is_high_enough(): void
    {
        Gateway::firstOrCreate(['uuid' => 'balance'], ['name' => 'Balance', 'status' => 'active']);
        Cache::forget('gateways');
        $pay = fn () => $this->actingAs($this->customer->fresh())->get($this->get(route('front.invoices.pay', ['invoice' => $this->invoice, 'gateway' => 'balance']))->headers->get('Location'));
        $this->actingAs($this->customer);

        $this->customer->update(['balance' => 1]);
        $pay();
        $this->assertSame(Invoice::STATUS_FAILED, $this->invoice->fresh()->status);

        $this->customer->fresh()->update(['balance' => 100]);
        $pay();
        $this->assertSame([Invoice::STATUS_PAID, 90.0], [$this->invoice->fresh()->status, (float) $this->customer->fresh()->balance]);
    }

    public function test_only_who_can_pay_the_invoice_comes_back_to_it(): void
    {
        $this->actingAs(Customer::factory()->create())->get($this->cancelAddress())->assertForbidden();
    }

    private function leave(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->get($this->cancelAddress());
    }

    private function cancelAddress(): string
    {
        return route('gateways.cancel', ['invoice' => $this->invoice->uuid, 'gateway' => 'none']);
    }

    private function stored(): array
    {
        return [
            DB::table('invoices')->where('id', $this->invoice->id)->first(),
            DB::table('invoice_items')->where('invoice_id', $this->invoice->id)->get()->all(),
            DB::table('services')->where('id', $this->service->id)->first(),
            DB::table('service_renewals')->where('service_id', $this->service->id)->get()->all(),
            DB::table('customers')->where('id', $this->customer->id)->value('balance'),
            DB::table('invoice_logs')->where('invoice_id', $this->invoice->id)->count(),
        ];
    }
}
