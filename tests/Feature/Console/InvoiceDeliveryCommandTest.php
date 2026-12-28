<?php

namespace Tests\Feature\Console;

use App\Events\Core\Service\ServiceRenewed;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Services\Billing\InvoiceService;
use App\Services\Core\LocaleService;
use App\Services\Provisioning\ServiceService;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\ThrowingInvoiceItem;
use Tests\Fixtures\ThrowingProductType;
use Tests\TestCase;

class InvoiceDeliveryCommandTest extends TestCase
{
    use RefreshDatabase;

    private bool $secondRunStarted = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([LocaleService::DOWNLOAD_HOST.'*' => Http::response('', 404)]);
    }

    public function test_unsupported_paid_items_make_command_fail_without_stopping_the_batch(): void
    {
        Customer::factory()->create();
        $invoice = Invoice::factory()->create([
            'status' => Invoice::STATUS_PAID,
            'paid_at' => now()->subHour(),
        ]);
        $first = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'unsupported-a']);
        $second = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'unsupported-b']);

        $this->artisan('invoices:delivery')
            ->expectsOutputToContain("Service delivery failed for invoice item {$first->id}")
            ->expectsOutputToContain("Service delivery failed for invoice item {$second->id}")
            ->assertExitCode(Command::FAILURE);
    }

    public function test_recent_renewal_is_skipped_without_failure(): void
    {
        Customer::factory()->create();
        $invoice = Invoice::factory()->create([
            'status' => Invoice::STATUS_PAID,
            'paid_at' => now(),
        ]);
        $item = InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'renewal']);

        $this->artisan('invoices:delivery')
            ->expectsOutputToContain("Skipping invoice item {$item->id}")
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_funds_are_credited_once_by_successive_delivery_runs(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $item = $this->paidFundItem($customer);

        Artisan::call('invoices:delivery');
        Artisan::call('invoices:delivery');

        $this->assertNotNull($item->fresh()->delivered_at);
        $this->assertEqualsWithDelta(50.0, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_funds_are_credited_once_when_two_delivery_runs_overlap(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $item = $this->paidFundItem($customer);
        // A second run starts while the first one has credited the balance but not yet marked the line delivered.
        ActionLog::creating(fn () => $this->startSecondDeliveryRunOnce());

        Artisan::call('invoices:delivery');

        $this->assertTrue($this->secondRunStarted);
        $this->assertNotNull($item->fresh()->delivered_at);
        $this->assertEqualsWithDelta(50.0, (float) $customer->fresh()->balance, 0.001, 'a paid fund line is credited once even when two delivery runs overlap');
    }

    public function test_funds_are_credited_once_when_a_delivery_starts_from_an_outdated_copy_of_the_line(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $item = $this->paidFundItem($customer);
        $first = InvoiceItem::find($item->id);
        $outdated = InvoiceItem::find($item->id);

        $this->assertTrue($first->tryDeliver());
        $outdated->tryDeliver();

        $this->assertEqualsWithDelta(50.0, (float) $customer->fresh()->balance, 0.001, 'a line already delivered is not delivered again from a copy loaded before');
    }

    public function test_a_line_cancelled_after_it_was_loaded_is_not_delivered(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $item = $this->paidFundItem($customer);
        $outdated = InvoiceItem::find($item->id);
        DB::table('invoice_items')->where('id', $item->id)->update(['cancelled_at' => now()]);

        $outdated->tryDeliver();

        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->balance, 0.001, 'a line cancelled in the meantime is not delivered from a copy loaded before');
    }

    public function test_a_line_being_delivered_is_not_delivered_again(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $item = $this->paidFundItem($customer);
        $this->assertTrue(Schema::hasColumn('invoice_items', 'delivering_at'), 'delivery runs record the line they are delivering');
        DB::table('invoice_items')->where('id', $item->id)->update(['delivering_at' => now()->subMinutes(5)]);

        $this->assertFalse($item->fresh()->tryDeliver());
        $this->assertNull($item->fresh()->delivered_at);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->balance, 0.001, 'a line another run is delivering is left to that run');
    }

    public function test_a_line_left_reserved_by_a_stopped_run_is_delivered_later(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $item = $this->paidFundItem($customer);
        $this->assertTrue(Schema::hasColumn('invoice_items', 'delivering_at'), 'delivery runs record the line they are delivering');
        DB::table('invoice_items')->where('id', $item->id)->update(['delivering_at' => now()->subMinutes(InvoiceItem::DELIVERY_RESERVATION_MINUTES + 1)]);

        Artisan::call('invoices:delivery');

        $this->assertNotNull($item->fresh()->delivered_at);
        $this->assertEqualsWithDelta(50.0, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_a_paid_order_creates_one_service_with_a_later_delivery_run(): void
    {
        $customer = Customer::factory()->create();
        $invoice = $this->pendingServiceInvoice($customer);

        $invoice->complete();
        Artisan::call('invoices:delivery');

        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);
        $this->assertSame(1, Service::where('customer_id', $customer->id)->count());
        $this->assertNotNull($invoice->items()->first()->delivered_at, 'the delivery run delivers the line once the order is completed');
    }

    public function test_a_paid_order_creates_one_service_when_a_delivery_run_starts_during_completion(): void
    {
        $customer = Customer::factory()->create();
        $invoice = $this->pendingServiceInvoice($customer);
        // The scheduled run fires once the invoice is paid, while the completion listeners still create the service.
        Service::created(fn () => $this->startSecondDeliveryRunOnce());

        $invoice->complete();

        $this->assertTrue($this->secondRunStarted);
        $this->assertSame(1, Service::where('customer_id', $customer->id)->count(), 'one paid order line creates one service even when a delivery run starts during completion');
    }

    public function test_a_paid_renewal_renews_once_when_a_delivery_starts_during_completion(): void
    {
        $customer = Customer::factory()->create();
        $service = $this->createServiceModel($customer->id);
        $invoice = ServiceService::createRenewalInvoice($service, 'monthly', InvoiceService::CREATE_INVOICE);
        $itemId = $invoice->items()->first()->id;
        // A staff member delivers the line while the completion listeners renew the service.
        Event::listen(ServiceRenewed::class, function () use ($itemId) {
            if (! $this->secondRunStarted) {
                $this->secondRunStarted = true;
                InvoiceItem::find($itemId)->tryDeliver();
            }
        });

        $invoice->fresh()->complete();

        $this->assertTrue($this->secondRunStarted);
        $this->assertSame(1, (int) $service->fresh()->renewals, 'a paid renewal line renews the service once');
    }

    public function test_a_line_another_run_reserves_meanwhile_is_left_to_it_without_failure(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $item = $this->paidFundItem($customer);
        // Another run reserves the line after this run has listed it.
        InvoiceItem::retrieved(fn (InvoiceItem $loaded) => DB::table('invoice_items')->where('id', $loaded->id)->update(['delivering_at' => now()]));

        $this->artisan('invoices:delivery')
            ->expectsOutputToContain("Invoice item {$item->id} is already being delivered")
            ->doesntExpectOutputToContain("Service delivery failed for invoice item {$item->id}")
            ->assertExitCode(Command::SUCCESS);

        $this->assertNull($item->fresh()->delivered_at);
        $this->assertEqualsWithDelta(0.0, (float) $customer->fresh()->balance, 0.001);
    }

    public function test_a_line_whose_delivery_raises_an_error_is_reported_and_the_next_lines_are_delivered(): void
    {
        Exceptions::fake();
        $customer = Customer::factory()->create(['balance' => 0]);
        $faulty = $this->paidLineRaising(new \TypeError('line type error'), $customer);
        $next = $this->paidFundItem($customer);

        $exit = $this->runDelivery();

        $this->assertStringContainsString("Service delivery failed for invoice item {$faulty->id} : line type error", Artisan::output());
        $this->assertNotNull($next->fresh()->delivered_at, 'the lines after a line in error are delivered by the same run');
        $this->assertEqualsWithDelta(50.0, (float) $customer->fresh()->balance, 0.001);
        $this->assertNull($faulty->fresh()->delivered_at);
        $this->assertSame(Command::FAILURE, $exit, 'a run that met an error ends as failed');
        Exceptions::assertReported(fn (\TypeError $e) => $e->getMessage() === 'line type error');
        Exceptions::assertReportedCount(1);
    }

    public function test_a_line_in_error_does_not_hold_back_the_lines_of_the_next_runs(): void
    {
        $customer = Customer::factory()->create(['balance' => 0]);
        $faulty = $this->paidLineRaising(new \TypeError('line type error'), $customer);
        $this->runDelivery();
        $later = $this->paidFundItem($customer);

        $exit = $this->runDelivery();

        $this->assertStringContainsString("Service delivery failed for invoice item {$faulty->id} : line type error", Artisan::output());
        $this->assertNotNull($later->fresh()->delivered_at, 'a line paid later is delivered while an older line stays in error');
        $this->assertNull($faulty->fresh()->delivering_at, 'the line in error is left free for the next run');
        $this->assertSame(Command::FAILURE, $exit);
    }

    public function test_a_line_whose_delivery_fails_is_announced_without_failing_the_run(): void
    {
        Exceptions::fake();
        $customer = Customer::factory()->create(['balance' => 0]);
        $failing = $this->paidLineRaising(new \RuntimeException('server unreachable'), $customer);
        $next = $this->paidFundItem($customer);

        $exit = $this->runDelivery();

        $this->assertStringContainsString("Service delivery failed for invoice item {$failing->id} : server unreachable", Artisan::output());
        $this->assertNotNull($next->fresh()->delivered_at);
        $this->assertSame(Command::SUCCESS, $exit);
        Exceptions::assertNothingReported();
    }

    public function test_a_service_whose_delivery_raises_an_error_is_reported_and_the_next_deliveries_go_on(): void
    {
        Exceptions::fake();
        app('extension')->addProductType(new ThrowingProductType(new \TypeError('service type error')));
        $customer = Customer::factory()->create(['balance' => 0]);
        $faulty = $this->serviceToCreateManually($customer, ThrowingProductType::UUID);
        $next = $this->serviceToCreateManually($customer, 'none');
        $line = $this->paidFundItem($customer);

        $exit = $this->runDelivery();

        $this->assertStringContainsString("Service {$faulty->id} delivery failed : service type error", Artisan::output());
        $this->assertSame(Service::STATUS_ACTIVE, $next->fresh()->status, 'the services after a service in error are delivered by the same run');
        $this->assertNotNull($line->fresh()->delivered_at, 'the paid lines are delivered by the same run');
        $this->assertSame(Service::STATUS_PENDING, $faulty->fresh()->status);
        $this->assertSame('1', $faulty->fresh()->getMetadata('must_created_manually'), 'the service in error is tried again by the next run');
        $this->assertSame(Command::FAILURE, $exit);
        Exceptions::assertReported(fn (\TypeError $e) => $e->getMessage() === 'service type error');
        Exceptions::assertReportedCount(1);
    }

    public function test_a_renewal_followed_by_an_error_is_applied_once_by_successive_runs(): void
    {
        Exceptions::fake();
        Event::listen(ServiceRenewed::class, fn () => throw new \TypeError('renewal type error'));
        $customer = Customer::factory()->create();
        $service = $this->createServiceModel($customer->id);
        $line = $this->paidRenewalLine($service);

        $this->runDelivery();
        $this->runDelivery();

        $this->assertSame(1, (int) $service->fresh()->renewals, 'a paid renewal is applied once, whatever fails after it');
        $this->assertNotNull($line->fresh()->delivered_at);
        $this->assertSame('renewal type error', $service->fresh()->delivery_errors);
        Exceptions::assertReportedCount(1);
    }

    public function test_a_renewal_stopped_by_an_error_before_it_is_applied_is_left_to_the_next_run(): void
    {
        $customer = Customer::factory()->create();
        $service = $this->createServiceModel($customer->id);
        DB::table('services')->where('id', $service->id)->update(['expires_at' => null]);
        $line = $this->paidRenewalLine($service);

        $exit = $this->runDelivery();

        $this->assertStringContainsString("Service delivery failed for invoice item {$line->id} : ", Artisan::output());
        $this->assertSame(0, (int) $service->fresh()->renewals);
        $this->assertNull($line->fresh()->delivered_at, 'a renewal that was not applied stays to be delivered');
        $this->assertSame(Command::FAILURE, $exit);
    }

    // An error that ends the run is returned as its class name, so the test fails on an assertion.
    private function runDelivery(): int|string
    {
        return rescue(fn () => Artisan::call('invoices:delivery'), fn (\Throwable $e) => $e::class, false);
    }

    private function paidLineRaising(\Throwable $failure, Customer $customer): InvoiceItem
    {
        app('extension')->addInvoiceItem(new ThrowingInvoiceItem($failure));
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PAID,
            'paid_at' => now()->subHour(),
        ]);

        return InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => ThrowingInvoiceItem::TYPE]);
    }

    private function paidRenewalLine(Service $service): InvoiceItem
    {
        $invoice = Invoice::factory()->create([
            'customer_id' => $service->customer_id,
            'status' => Invoice::STATUS_PAID,
            'paid_at' => now()->subHour(),
        ]);

        return InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'type' => 'renewal', 'related_id' => $service->id, 'data' => ['billing' => 'monthly']]);
    }

    private function serviceToCreateManually(Customer $customer, string $type): Service
    {
        $service = $this->createServiceModel($customer->id, Service::STATUS_PENDING);
        $service->update(['type' => $type]);
        $service->attachMetadata('must_created_manually', '1');

        return $service;
    }

    private function paidFundItem(Customer $customer): InvoiceItem
    {
        $invoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => Invoice::STATUS_PAID,
            'paid_at' => now()->subHour(),
        ]);

        return InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'type' => 'add_fund',
            'quantity' => 1,
            'unit_price_ht' => 50,
            'unit_price_ttc' => 50,
        ]);
    }

    private function pendingServiceInvoice(Customer $customer): Invoice
    {
        $product = $this->createProductModel();
        $invoice = Invoice::create([
            'customer_id' => $customer->id, 'status' => Invoice::STATUS_PENDING,
            'total' => 12, 'subtotal' => 10, 'tax' => 2, 'setupfees' => 0, 'notes' => '',
            'currency' => 'EUR', 'due_date' => now()->addDays(7),
        ]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id, 'name' => 'Service', 'description' => 'Service', 'quantity' => 1,
            'unit_price_ht' => 10, 'unit_price_ttc' => 12, 'unit_setup_ht' => 0, 'unit_setup_ttc' => 0,
            'type' => 'service', 'related_id' => $product->id,
            'data' => ['billing' => 'monthly', 'currency' => 'EUR'],
        ]);

        return $invoice->fresh();
    }

    private function startSecondDeliveryRunOnce(): void
    {
        if ($this->secondRunStarted) {
            return;
        }
        $this->secondRunStarted = true;
        Artisan::call('invoices:delivery');
    }
}
