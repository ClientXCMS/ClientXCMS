<?php

namespace Tests\Feature\Services;

use App\Exceptions\WrongPaymentException;
use App\Models\Account\Customer;
use App\Models\Admin\Setting;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Services\Billing\InvoiceService;
use App\Services\Provisioning\ServiceService;
use Database\Seeders\GatewaySeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\SharedInvoices;
use Tests\TestCase;

class ServiceAddedToInvoiceTest extends TestCase
{
    use RefreshDatabase, SharedInvoices;

    private Customer $customer;

    /** Waits for its payment and holds one service. */
    private Invoice $invoice;

    private Service $added;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');
        $this->seed(GatewaySeeder::class);
        Setting::updateSettings(['billing_mode' => InvoiceService::PRO_FORMA, 'remove_pending_invoice_type' => 'cancel']);
        $this->customer = $this->createCustomerModel();
        $this->invoice = $this->invoiceOf($this->renewableService());
        $this->added = $this->renewableService()->fresh();
    }

    public static function additions(): array
    {
        return [
            'added by the team' => [fn (Service $service, Invoice $invoice) => $invoice->addService($service)],
            'renewed on this invoice' => [fn (Service $service, Invoice $invoice) => ServiceService::createRenewalInvoice($service, 'monthly', InvoiceService::APPEND_SERVICE, $invoice->id)],
        ];
    }

    #[DataProvider('additions')]
    public function test_an_invoice_is_held_before_a_service_is_added_to_it(\Closure $add): void
    {
        $locks = $this->locksOf(fn () => $add($this->added, $this->invoice->fresh()));

        $this->assertSame([["services {$this->added->id}", "invoices {$this->invoice->id}"]], $locks);
        $this->assertSame($this->invoice->id, $this->added->fresh()->invoice_id);
        $this->assertEquals($this->invoice->fresh()->items->sum('unit_price_ht'), $this->invoice->fresh()->subtotal);
    }

    public static function closings(): array
    {
        return [
            'cancelled' => [fn (Invoice $invoice) => $invoice->cancel()],
            'deleted' => [fn (Invoice $invoice) => $invoice->deleteWithLines()],
            'paid' => [fn (Invoice $invoice) => $invoice->complete()],
            'issued' => [fn (Invoice $invoice) => $invoice->forceFill(['issued_at' => now()])->saveQuietly()],
        ];
    }

    #[DataProvider('closings')]
    public function test_an_invoice_closed_meanwhile_takes_no_service(\Closure $close): void
    {
        $copy = $this->invoice->fresh();
        $this->onceAfter('select `invoice_id` from `services`', fn () => $close(Invoice::find($this->invoice->id)));

        $refusal = rescue(fn () => $copy->addService($this->added), fn (\Throwable $e) => $e, false);

        $this->assertSame(0, InvoiceItem::withTrashed()->where('related_id', $this->added->id)->where('type', 'renewal')->count());
        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('admin.invoices.draft.closed'), $refusal->getMessage());
        $this->assertNull($this->added->fresh()->invoice_id);
        $this->assertSame(0, ServiceRenewals::withTrashed()->where('service_id', $this->added->id)->count());
    }

    public function test_the_two_invoices_of_a_moving_service_are_held_in_the_same_order_both_ways(): void
    {
        $other = $this->invoiceOf($this->added);
        $this->serviceOn($other);
        $this->serviceOn($this->invoice);
        $invoices = ["invoices {$this->invoice->id}", "invoices {$other->id}"];
        $held = fn (array $locks) => array_values(array_filter($locks[0], fn (string $lock) => str_starts_with($lock, 'invoices')));

        $this->assertSame($invoices, $held($this->locksOf(fn () => $this->invoice->fresh()->addService($this->added->fresh()))));
        $this->assertSame($invoices, $held($this->locksOf(fn () => $other->fresh()->addService($this->added->fresh()))));
        $this->assertSame($other->id, $this->added->fresh()->invoice_id);
    }

    public static function changes(): array
    {
        return self::additions() + [
            'renewed for another period' => [fn (Service $service) => ServiceService::createRenewalInvoice($service, 'quarterly')],
            'leaving a shared invoice' => [fn (Service $service, Invoice $invoice) => $invoice->withdrawService($invoice->items->first()->relatedType())],
            'paid' => [fn (Service $service, Invoice $invoice) => $invoice->complete()],
            'deleted' => [fn (Service $service) => $service->delete()],
        ];
    }

    #[DataProvider('changes')]
    public function test_the_renewals_of_the_other_services_stay_free(\Closure $change): void
    {
        $this->serviceOn($this->invoice);
        $searches = [];
        DB::listen(function (QueryExecuted $query) use (&$searches) {
            $held = str_starts_with($query->sql, 'update `service_renewals`') || preg_match('/ from `service_renewals` .* for update/', $query->sql);
            if ($held && ! preg_match('/ where ((`service_renewals`\.)?`id` (= \?|in \()|0 = 1 )/', $query->sql)) {
                $searches[] = $query->sql;
            }
        });

        $change($this->added, $this->invoice->fresh());

        $this->assertSame([], $searches);
    }

    public static function changesOfItsServices(): array
    {
        return [
            'moved to a draft' => [fn (Service $service, Invoice $invoice, Invoice $draft) => $draft->addService($service)],
            'renewed for another period' => [fn (Service $service) => ServiceService::createRenewalInvoice($service, 'quarterly')],
            'leaving' => [fn (Service $service, Invoice $invoice) => $invoice->withdrawService($service)],
            'replaced' => [fn (Service $service, Invoice $invoice) => $invoice->closeFor($service, 'renewal_replaced')],
            'cancelled' => [fn (Service $service, Invoice $invoice) => $invoice->cancel()],
            'cancelled by the customer' => [fn (Service $service, Invoice $invoice) => $invoice->cancelUnpaid()],
            'deleted' => [fn (Service $service, Invoice $invoice) => $invoice->deleteWithLines()],
        ];
    }

    #[DataProvider('changesOfItsServices')]
    public function test_a_change_given_up_after_some_attempts_leaves_no_trace(\Closure $change): void
    {
        [$service, $draft] = [$this->invoice->items->first()->relatedType(), $this->draft()];
        $joining = Service::factory()->count(10)->create(['customer_id' => $this->customer->id])->modelKeys();
        Notification::fake();
        Http::fake();
        [$writes, $events, $elsewhere] = [[], [], false];
        Event::listen('App\\*', function (string $event) use (&$events) {
            $events[] = $event;
        });
        DB::listen(function (QueryExecuted $query) use (&$writes, &$joining, &$elsewhere) {
            if ($elsewhere) {
                return;
            }
            if (! str_starts_with($query->sql, 'select')) {
                $writes[] = $query->sql;
            }
            if (str_starts_with($query->sql, 'select `id` from `services` where `invoice_id` in')) {
                $elsewhere = true;
                $this->assertNotEmpty($joining, 'The attempts must be limited.');
                Service::whereKey(array_pop($joining))->toBase()->update(['invoice_id' => $this->invoice->id]);
                $elsewhere = false;
            }
        });

        $refusal = rescue(fn () => $change($service->fresh(), $this->invoice->fresh(), $draft), fn (\Throwable $e) => $e, false);

        $this->assertInstanceOf(WrongPaymentException::class, $refusal);
        $this->assertSame(__('extensions.settings.processing_error'), $refusal->getMessage());
        $this->assertSame([[], []], [$writes, $events]);
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    private function invoiceOf(Service $service): Invoice
    {
        $invoice = ServiceService::createRenewalInvoice($service->fresh(), 'monthly');

        return $invoice->fresh();
    }
}
