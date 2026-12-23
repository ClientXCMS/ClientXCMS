<?php

namespace Tests\Feature\Console;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Tests\Fixtures\ThrowingInvoiceItem;
use Tests\Fixtures\ThrowingProductType;
use Tests\TestCase;

class InvoiceDeliveryCommandTest extends TestCase
{
    use RefreshDatabase;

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
        $this->assertNull($faulty->fresh()->delivered_at);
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
}
