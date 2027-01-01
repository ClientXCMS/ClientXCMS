<?php

namespace Tests\Feature\Console;

use App\Events\Core\Service\ServiceRenewed;
use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

    /** A run that was stopped frees the task after 30 minutes at most. */
    public function test_the_task_runs_once_at_a_time(): void
    {
        $task = collect(app(Schedule::class)->events())->firstWhere('description', 'invoices:delivery');
        $this->assertTrue($task->filtersPass(app()));

        $task->mutex->create($task);

        $this->assertFalse($task->filtersPass(app()));
        $this->assertSame(30, $task->expiresAt);
        $task->mutex->forget($task);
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
}
